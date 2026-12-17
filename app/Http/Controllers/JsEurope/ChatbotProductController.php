<?php

namespace App\Http\Controllers\JsEurope;

use App\Models\Product;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ChatbotProductController
{
    private const STORE_CODE = 'agri';
    private const PRODUCT_BASE_URL = 'https://jseurope.shop/product.html?slug=';
    private const CURRENCY = 'EUR';

    public function index(Request $request)
    {
        $this->rateLimit($request);

        $store = $this->agriStore();

        $query = Product::where('store_id', $store->id)
            ->where('status', Product::STATUS_PUBLISHED)
            ->with([
                'category',
                'brand',
                'variants' => fn ($q) => $q->where('is_active', true)->with('inventory'),
                'media',
            ]);

        // Keyword search (name, slug, description, SKU, brand, category, attributes)
        if ($request->filled('q')) {
            $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $request->string('q')->toString()) . '%';
            $query->where(function ($q) use ($term, $store) {
                $q->where('name', 'ilike', $term)
                  ->orWhere('slug', 'ilike', $term)
                  ->orWhere('description', 'ilike', $term)
                  ->orWhereHas('variants', fn ($v) => $v->where('store_id', $store->id)->where('sku', 'ilike', $term))
                  ->orWhereHas('brand', fn ($b) => $b->where('store_id', $store->id)->where('name', 'ilike', $term))
                  ->orWhereHas('category', fn ($c) => $c->where('store_id', $store->id)->where('name', 'ilike', $term))
                  ->orWhereHas('attributeValues', fn ($a) => $a->where('value_text', 'ilike', $term));
            });
        }

        if ($request->filled('category')) {
            $query->whereHas('category', function ($q) use ($request, $store) {
                $q->where('store_id', $store->id)
                  ->where(function ($c) use ($request) {
                      $c->where('slug', $request->category)
                        ->orWhere('name', 'ilike', $request->category);
                  });
            });
        }

        if ($request->filled('brand')) {
            $query->whereHas('brand', function ($q) use ($request, $store) {
                $q->where('store_id', $store->id)
                  ->where(function ($b) use ($request) {
                      $b->where('slug', $request->brand)
                        ->orWhere('name', 'ilike', $request->brand);
                  });
            });
        }

        if ($request->filled('reference')) {
            $query->whereHas('variants', function ($q) use ($request, $store) {
                $q->where('store_id', $store->id)
                  ->where('sku', 'ilike', '%' . $request->reference . '%');
            });
        }

        $minPrice = $request->input('min_price');
        $maxPrice = $request->input('max_price');
        if (is_numeric($minPrice)) {
            $query->whereHas('variants', fn ($q) => $q->where('is_active', true)->where('price', '>=', $minPrice));
        }
        if (is_numeric($maxPrice)) {
            $query->whereHas('variants', fn ($q) => $q->where('is_active', true)->where('price', '<=', $maxPrice));
        }

        if ($request->boolean('available') || $request->boolean('in_stock')) {
            $query->whereHas('variants', function ($q) use ($store) {
                $q->where('is_active', true)
                  ->whereHas('inventory', function ($inv) use ($store) {
                      $inv->where('store_id', $store->id)
                          ->whereRaw('on_hand - reserved > 0');
                  });
            });
        }

        $sort = $request->input('sort', 'newest');
        match ($sort) {
            'price_asc' => $query->orderBy(
                \App\Models\ProductVariant::select('price')
                    ->whereColumn('product_variants.product_id', 'products.id')
                    ->where('is_active', true)
                    ->orderBy('price')
                    ->limit(1)
            ),
            'price_desc' => $query->orderByDesc(
                \App\Models\ProductVariant::select('price')
                    ->whereColumn('product_variants.product_id', 'products.id')
                    ->where('is_active', true)
                    ->orderByDesc('price')
                    ->limit(1)
            ),
            default => $query->orderByDesc('published_at')->orderByDesc('created_at'),
        };

        $perPage = min(max((int) $request->input('per_page', 20), 1), 50);
        $paginated = $query->paginate($perPage);

        $data = $paginated->getCollection()->map(fn (Product $product) => $this->toListItem($product));

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $id)
    {
        $this->rateLimit($request);

        $store = $this->agriStore();

        $product = Product::where('store_id', $store->id)
            ->where('status', Product::STATUS_PUBLISHED)
            ->where(function ($q) use ($id) {
                $q->where('public_id', $id)
                  ->orWhere('slug', $id)
                  ->orWhere('id', is_numeric($id) ? $id : null);
            })
            ->with([
                'category',
                'brand',
                'variants' => fn ($q) => $q->where('is_active', true)->with('inventory'),
                'media',
                'attributeValues.definition',
            ])
            ->firstOrFail();

        return response()->json($this->toDetail($product));
    }

    private function agriStore(): Store
    {
        $store = Store::where('code', self::STORE_CODE)->where('status', 'active')->first();

        if (!$store) {
            abort(503, 'JS Europe store is not available.');
        }

        return $store;
    }

    private function rateLimit(Request $request): void
    {
        $key = 'jseurope-chatbot:' . ($request->ip() ?? 'unknown');
        $max = (int) env('JSEUROPE_CHATBOT_RATE_LIMIT', 60);

        if (RateLimiter::tooManyAttempts($key, $max)) {
            abort(429, 'Too many requests. Please try again later.');
        }

        RateLimiter::hit($key, 60);
    }

    private function primaryVariant(Product $product): ?\App\Models\ProductVariant
    {
        return $product->variants->first();
    }

    private function isAvailable(Product $product): bool
    {
        foreach ($product->variants as $variant) {
            $inv = $variant->inventory;
            if ($inv && ($inv->on_hand - $inv->reserved) > 0) {
                return true;
            }
        }
        return false;
    }

    private function primaryImage(Product $product): ?string
    {
        $media = $product->media->sortBy('sort_order')->firstWhere('is_primary', true)
            ?? $product->media->sortBy('sort_order')->first();

        return $media?->url;
    }

    private function toListItem(Product $product): array
    {
        $variant = $this->primaryVariant($product);
        $price = $variant ? (float) $variant->price : null;

        return [
            'id' => $product->public_id,
            'slug' => $product->slug,
            'name' => $product->name,
            'reference' => $variant?->sku,
            'brand' => $product->brand?->name,
            'category' => $product->category?->name,
            'price' => $price,
            'currency' => self::CURRENCY,
            'available' => $this->isAvailable($product),
            'image_url' => $this->primaryImage($product),
            'product_url' => self::PRODUCT_BASE_URL . urlencode($product->slug),
        ];
    }

    private function toDetail(Product $product): array
    {
        $base = $this->toListItem($product);
        $variant = $this->primaryVariant($product);
        $price = $variant ? (float) $variant->price : null;

        $characteristics = [];
        foreach ($product->attributeValues as $av) {
            $def = $av->definition;
            if (!$def) {
                continue;
            }
            $value = $av->value_text
                ?? $av->value_integer
                ?? $av->value_decimal
                ?? ($av->value_boolean !== null ? ($av->value_boolean ? 'true' : 'false') : null)
                ?? $av->value_date;
            if ($value === null || $value === '') {
                continue;
            }
            $characteristics[] = [
                'code' => $def->code,
                'label' => $def->label,
                'value' => (string) $value,
            ];
        }

        $warranty = $this->attributeValue($characteristics, ['garantie', 'warranty', 'garantie_ans']);
        $delivery = $this->attributeValue($characteristics, ['delai_livraison', 'delivery_delay', 'delai', 'livraison']);
        $financing = $this->attributeValue($characteristics, ['financement', 'financing', 'paiement_fractionne']);

        $images = $product->media->sortBy('sort_order')->map(fn ($m) => $m->url)->filter()->values()->all();

        return array_merge($base, [
            'description' => $product->description,
            'price_ttc' => $price,
            'price_ht' => $price !== null ? round($price / 1.20, 2) : null, // assumes 20% VAT if price is TTC
            'characteristics' => $characteristics,
            'delivery_delay' => $delivery,
            'warranty' => $warranty,
            'financing_available' => $financing !== null ? (bool) filter_var($financing, FILTER_VALIDATE_BOOLEAN) : null,
            'images' => $images,
        ]);
    }

    private function attributeValue(array $characteristics, array $codes): ?string
    {
        foreach ($characteristics as $c) {
            if (in_array(strtolower($c['code']), array_map('strtolower', $codes), true)) {
                return $c['value'];
            }
        }
        return null;
    }
}
