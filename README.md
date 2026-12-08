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
| PDPL portability: the merchant downloads their data from the embedded page | `/zid/embedded/api/export`, `zid:export {store}`, `Zid::exportStore()` + `Zid::on('store.export', …)` |
| Monitoring: failures recorded, forwarded to Sentry & co | `zid_errors`, `Zid::onError(…)`, `/zid/health` |
| Owner console (Arabic/English) | `/zid/admin` (needs `ZID_ADMIN_TOKEN`) |
| Zero-downtime secret rotation | `ZID_CLIENT_SECRET_PREVIOUS`, `ZID_APP_EVENTS_SECRET_PREVIOUS`, `zid:rotate-webhooks` |
| Develop offline / check like the reviewers | `php artisan zid:local`, `php artisan zid:ready` |

Run a queue worker (`php artisan queue:work`): webhooks are processed there.
`zid:install` also writes a commented `# ZID_ADMIN_TOKEN=` line: set it (`openssl rand -hex 32`) to turn on `/zid/health` and `/zid/admin`.
Customise with `vendor:publish --tag=zid-config|zid-views|zid-lang|zid-migrations`. Set `ZID_ROUTES=false` to register the routes yourself.

A fresh Laravel 13 app with this package scores **Zid Ready 100/100**. Its 28 feature tests pass on SQLite, PostgreSQL 16 and MariaDB 10.11. The migrations use only the schema builder, with no SQLite-only SQL.

## Monitoring and error tracking
The package records its failures in `zid_errors`:
- API errors, with the status and the endpoint;
- 429s;
- token refresh failures;
- webhook job failures;
- install, purge and rotation failures.

`model:prune` deletes them after `ZID_KEEP_ERRORS_DAYS` (30) and is scheduled daily. Messages are cleaned of anything that looks like a credential.

Laravel's exception handler still gets real exceptions. To forward the package's failures with their context, add a hook. This Sentry example adds no dependency to the package:
```php
Zid::onError(function (\Throwable $e, array $ctx) {   // kind, store_id, status, endpoint, message
    \Sentry\withScope(function (\Sentry\State\Scope $scope) use ($e, $ctx) {
        $scope->setTag('zid_kind', $ctx['kind']);
        $scope->setContext('zid', $ctx);
        \Sentry\captureException($e);
    });
});
```
`GET /zid/health` returns JSON (version, stores installed and uninstalled, pending and failed webhook events, last refresh failure, error counts for the last hour and day). Send `Authorization: Bearer <ZID_ADMIN_TOKEN>` or `X-Zid-Admin-Token`. The route is stateless (no session). Without `ZID_ADMIN_TOKEN` it answers 404.

## Owner console
`GET /zid/admin` is a page for you, the app owner, in Arabic (right to left) or English (`?lang=en`). It shows:
- installed stores: store id, name, status, subscription, install and uninstall dates;
- the webhook backlog;
- recent errors.

It never shows tokens, emails or webhook credentials, and it is labelled unofficial.

You sign in with `ZID_ADMIN_TOKEN` through a CSRF-protected form. The session (httpOnly cookie) keeps a hash for 12 hours; the token never goes in a URL. Changing the token signs everyone out. Sign-in is limited to 10 tries per minute per IP. The page cannot be framed.

## Data export (PDPL portability)
`Zid::exportStore($storeId)` returns everything the package holds about a store:
- the store row, without tokens or webhook credentials;
- its webhook events;
- what your listeners attach.

```php
Zid::on('store.export', fn (ZidEvent $e) => $e->attach('notes', Note::where('store_id', $e->store->store_id)->get()));
```
The default embedded page links to `GET /zid/embedded/api/export`, authenticated exactly like `GET /zid/embedded/api/me` (`X-Zid-Context` header or `_ctx`). From the command line: `php artisan zid:export 12345 --output=store.json`.

## Rotating secrets without downtime
**Client secret:**
1. Set `ZID_CLIENT_SECRET_PREVIOUS` to the current secret.
2. Put the new secret in `ZID_CLIENT_SECRET` and deploy (`config:cache` if you cache config).
3. Rotate it in the Partner Dashboard. A token request refused as an unknown client is retried once with the other secret. The refresh token isn't used up by the refused try.
4. Remove the previous secret when the log line `Zid accepted ZID_CLIENT_SECRET_PREVIOUS` stops.

**App Market header secret:**
1. Set `ZID_APP_EVENTS_SECRET_PREVIOUS` to the current value and `ZID_APP_EVENTS_SECRET` to a new one. Both are accepted.
2. Change the header in the Partner Dashboard.
3. Remove the previous value.

**Store webhook passwords** (one random password per store): run `php artisan zid:rotate-webhooks` (`--store=ID` to limit it, `--dry-run` to preview), or from your machine `zdk webhooks rotate [--app-url https://your-app]`, which calls the owner route `POST /zid/admin/rotate-webhooks` (header `Authorization: Bearer <ZID_ADMIN_TOKEN>`; never the console session).
1. Every installed store gets a new password. The old one keeps working for `ZID_WEBHOOK_ROTATION_GRACE_HOURS` (24).
2. The store's webhooks are re-registered: `DELETE /managers/webhooks?original_id=<app id>` then one `POST` per event, because Zid documents no update call.

During those few requests a store has no webhooks. The `webhooks.rotated` event carries `deleted_at` and `registered_at` so you can reconcile that window.

Calls go through the store's client, so the 55-per-minute limit holds. Stores with webhooks this package didn't register are skipped. On failure the old password is restored and the missing webhooks are re-created. Run it at a quiet hour.

**`APP_KEY`** (encrypts the tokens): use Laravel's `APP_PREVIOUS_KEYS`.

**ZATCA QR:** `\ZidDevKit\Laravel\Zatca::qr($seller, $vatNumber, $total, $vat)` builds the Base64 TLV for simplified tax invoices. `zdk zatca decode <b64>` validates any QR.

### بالعربي
`composer require` ثم `php artisan zid:install`، وتطبيق Laravel الموجود عندك صار تطبيق زد:
- التثبيت والتوكنات المشفرة.
- الويب هوكس الموثقة بدون تكرار.
- الصفحة المدمجة.
- أحداث Laravel عادية: `Zid::on('order.create', ...)`.

للتطوير بدون إنترنت شغّل `php artisan zid:local`، وللفحص `php artisan zid:ready`.

وكمان:
- مراقبة الأخطاء (`Zid::onError` لـ Sentry) و`/zid/health`.
- لوحة لمالك التطبيق `/zid/admin` بالعربي والإنجليزي، بحماية `ZID_ADMIN_TOKEN`.
- تصدير بيانات المتجر للتاجر (نظام حماية البيانات الشخصية).
- تغيير الأسرار بدون توقف (`zid:rotate-webhooks`).

تعمل على SQLite وPostgreSQL وMySQL.
