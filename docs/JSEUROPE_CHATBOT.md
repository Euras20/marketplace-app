# JS Europe Chatbot API

Read-only public product endpoints for chatbot integration (tawk.to OpenAPI Server).

## Endpoints

- `GET /api/jseurope/products` — search with filters and pagination
- `GET /api/jseurope/products/{id}` — product details (id = public_id, slug or numeric id)

Only published products from the `agri` (JS Europe) store are returned.

## Authentication

Header: `X-API-Key: <key>`  
or `Authorization: Bearer <key>`

Set `JSEUROPE_CHATBOT_API_KEY` in `.env`.

## Rate limiting

60 requests per minute per IP by default (`JSEUROPE_CHATBOT_RATE_LIMIT`).

## Middleware registration

In `bootstrap/app.php` (Laravel 11+) or `app/Http/Kernel.php` (older):

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->alias([
        // ... existing
        'jseurope.chatbot' => \App\Http\Middleware\JsEuropeChatbotAuth::class,
    ]);
})
```

## OpenAPI

Full OpenAPI 3.0 specification: `docs/jseurope-chatbot-openapi.yaml`

Use it to configure the tawk.to OpenAPI Server integration.

## Notes

- Price is returned as stored on the primary active variant (treated as TTC).  
  `price_ht` is calculated at 20 % VAT when present.
- Warranty, delivery delay and financing are extracted from product attributes when codes match  
  (`garantie`, `delai_livraison`, `financement`, etc.). They are `null` otherwise.
- Product URL points to `https://jseurope.shop/product.html?slug={slug}`.
- No customer, order, payment or internal data is exposed.
