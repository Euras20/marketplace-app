<?php

namespace App\Jobs;

use App\Models\Brand;
use App\Models\Category;
use App\Models\ImportJob;
use App\Models\ImportRow;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductAttributeDefinition;
use App\Models\ProductAttributeValue;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class ProcessImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public ImportJob $importJob) {}

    public function handle(): void
    {
        $rows = ImportRow::where('import_job_id', $this->importJob->id)
            ->where('status', ImportRow::STATUS_VALID)
            ->get();

        foreach ($rows as $row) {
            if ($row->status === ImportRow::STATUS_PROCESSED) {
                continue;
            }

            try {
                $payload = $row->payload ?? [];
                $storeId = $this->importJob->store_id;

                $category = null;
                if (!empty($payload['category_slug'])) {
                    $category = Category::where('store_id', $storeId)
                        ->where('slug', $payload['category_slug'])
                        ->first();
                }

                $brand = null;
                if (!empty($payload['brand_slug'])) {
                    $brand = Brand::where('store_id', $storeId)
                        ->where('slug', $payload['brand_slug'])
                        ->first();
                }

                $slug = $payload['slug'] ?: Str::slug($payload['name'] ?? $row->sku);
                $base = $slug;
                $n = 1;
                while (Product::where('store_id', $storeId)->where('slug', $slug)->exists()) {
                    $slug = $base . '-' . $n++;
                }

                $product = Product::create([
                    'store_id' => $storeId,
                    'category_id' => $category?->id,
                    'brand_id' => $brand?->id,
                    'name' => $payload['name'] ?? $row->sku,
                    'slug' => $slug,
                    'description' => $payload['description'] ?? null,
                    'status' => Product::STATUS_PUBLISHED,
                    'published_at' => now(),
                ]);

                $variant = ProductVariant::create([
                    'store_id' => $storeId,
                    'product_id' => $product->id,
                    'sku' => $row->sku,
                    'variant_name' => $payload['variant_name'] ?? null,
                    'price' => $payload['price'] ?? 0,
                    'is_active' => true,
                ]);

                if (isset($payload['stock']) && $payload['stock'] !== '') {
                    Inventory::updateOrCreate(
                        ['product_variant_id' => $variant->id],
                        [
                            'store_id' => $storeId,
                            'on_hand' => (int) $payload['stock'],
                            'reserved' => 0,
                        ]
                    );
                }

                $imageUrl = $payload['image_url'] ?? null;
                if ($imageUrl) {
                    ProductMedia::create([
                        'store_id' => $storeId,
                        'product_id' => $product->id,
                        'storage_disk' => 'url',
                        'storage_path' => $imageUrl,
                        'is_primary' => true,
                        'sort_order' => 0,
                    ]);
                }

                foreach ($payload as $key => $value) {
                    if (!str_starts_with($key, 'attr_') || $value === null || $value === '') {
                        continue;
                    }
                    $code = substr($key, 5);
                    $def = ProductAttributeDefinition::where('store_id', $storeId)
                        ->where('code', $code)
                        ->first();
                    if (!$def) {
                        continue;
                    }
                    ProductAttributeValue::updateOrCreate(
                        ['product_id' => $product->id, 'attribute_definition_id' => $def->id],
                        ['store_id' => $storeId, 'value_text' => (string) $value]
                    );
                }

                $row->update([
                    'status' => ImportRow::STATUS_PROCESSED,
                    'created_product_id' => $product->id,
                ]);
            } catch (\Throwable $e) {
                $row->update([
                    'status' => ImportRow::STATUS_FAILED,
                    'error_messages' => [$e->getMessage()],
                ]);
            }
        }

        $failed = ImportRow::where('import_job_id', $this->importJob->id)
            ->where('status', ImportRow::STATUS_FAILED)
            ->exists();

        $this->importJob->update([
            'status' => $failed ? ImportJob::STATUS_COMPLETED_WITH_ERRORS : ImportJob::STATUS_COMPLETED,
            'processed_rows' => $rows->count(),
            'completed_at' => now(),
        ]);
    }
}
