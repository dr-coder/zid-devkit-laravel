# zid-devkit/laravel

Add Zid (zid.sa) to an **existing Laravel app** (11, 12 or 13; PHP 8.2+). Unofficial (part of Zid DevKit).

```bash
composer require zid-devkit/laravel
php artisan zid:install --embedded      # .env keys, migrations, and the URLs to paste into the Partner Dashboard
```

```php
// AppServiceProvider::boot()
use ZidDevKit\Laravel\Facades\Zid;
use ZidDevKit\Laravel\Events\ZidEvent;

Zid::on('order.create', function (ZidEvent $e) {
    $order = $e->client()->get("/managers/store/orders/{$e->id()}/view");
});
Zid::on('app.market.subscription.warning', fn (ZidEvent $e) => /* show a renewal banner */ null);
```

| You get | How |
|---|---|
| Install (OAuth, state check, reinstall updates the same store) | `/zid/oauth/redirect`, `/zid/oauth/callback` |
| Tokens encrypted at rest | `ZidStore` model, encrypted casts |
| API client: both tokens, Store-Id, 55/min per store, pause after a 429, refresh on 401 | `$store->zid()->get(...)`, `Zid::client($storeId)` |
| Webhooks: header secret / per-store Basic Auth, dedupe, queued, retried | `/zid/webhooks/app`, `/zid/webhooks/store/v1/{event}` |
| Embedded page + CSP + iframe context token (Safari-safe) | `/zid/embedded`, `Zid::embeddedStore($request)` |
| Daily token refresh | `zid:refresh-tokens` (scheduled automatically) |
| PDPL: tokens dropped at uninstall, data deleted `ZID_RETENTION_DAYS` (30) days later | `zid:purge` (scheduled) + `Zid::on('store.purge', …)` for your own tables |
| Develop offline / check like the reviewers | `php artisan zid:local`, `php artisan zid:ready` |

Run a queue worker (`php artisan queue:work`): webhooks are processed there.
Customise with `vendor:publish --tag=zid-config|zid-views|zid-lang|zid-migrations`. Set `ZID_ROUTES=false` to register the routes yourself.

A fresh Laravel 13 app with this package scores **Zid Ready 100/100** and passes 12 feature tests.

**ZATCA QR:** `\ZidDevKit\Laravel\Zatca::qr($seller, $vatNumber, $total, $vat)` builds the Base64 TLV for simplified tax invoices. `zdk zatca decode <b64>` validates any QR.

### بالعربي
`composer require` ثم `php artisan zid:install`، وتطبيق Laravel الموجود عندك صار تطبيق زد:
- التثبيت والتوكنات المشفرة.
- الويب هوكس الموثقة بدون تكرار.
- الصفحة المدمجة.
- أحداث Laravel عادية: `Zid::on('order.create', ...)`.

للتطوير بدون إنترنت شغّل `php artisan zid:local`، وللفحص `php artisan zid:ready`.
