<?php

/*
| Routes registered by ZidServiceProvider (config zid.routes = true). Partner Dashboard values:
|   Redirection URL  {APP_URL}/zid/oauth/redirect
|   Callback URL     {APP_URL}/zid/oauth/callback
|   Application URL  {APP_URL}/zid/embedded                (embedded apps)
|   Webhooks         {APP_URL}/zid/webhooks/app   + header  X-Zid-App-Secret: {ZID_APP_EVENTS_SECRET}
| Owner-only (ZID_ADMIN_TOKEN; 404 without it): GET /zid/health (Bearer token, JSON), GET /zid/admin (console),
|   POST /zid/admin/rotate-webhooks (Bearer token: rotate every store's webhook password — zdk webhooks rotate).
| Merchant, from inside the iframe (context token): GET /zid/embedded/api/me, GET /zid/embedded/api/export (PDPL portability).
| Store webhooks are registered automatically after install at {APP_URL}/zid/webhooks/store/v1/{event} with per-store Basic Auth.
| `php artisan zid:install` prints them for your APP_URL.
*/

use Illuminate\Support\Facades\Route;
use ZidDevKit\Laravel\Http\Controllers\AdminController;
use ZidDevKit\Laravel\Http\Controllers\EmbeddedController;
use ZidDevKit\Laravel\Http\Controllers\OAuthController;
use ZidDevKit\Laravel\Http\Controllers\WebhookController;
use ZidDevKit\Laravel\Http\Middleware\ZidEmbeddedCsp;
use ZidDevKit\Laravel\Models\ZidStore;

$prefix = trim((string) config('zid.prefix', 'zid'), '/');

// Browser routes: session (OAuth state) + CSP for the iframe.
Route::middleware('web')->prefix($prefix)->name('zid.')->group(function () {
    Route::get('oauth/redirect', [OAuthController::class, 'redirect'])->name('oauth.redirect');
    Route::get('oauth/callback', [OAuthController::class, 'callback'])->name('oauth.callback');

    Route::middleware(ZidEmbeddedCsp::class)->group(function () {
        Route::get('embedded', [EmbeddedController::class, 'show'])->name('embedded');
        Route::get('home', function () {
            $store = ZidStore::active()->findOrFail(session('zid_store_id'));

            return view('zid::embedded', ['store' => $store, 'dir' => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
                'ctx' => \ZidDevKit\Laravel\EmbeddedContext::issue($store, app()->getLocale())]);
        })->name('home');
    });

    Route::view('install-failed', 'zid::install-failed')->name('install.failed');

    // Owner console: session login (CSRF-protected form), never the token in a URL.
    Route::get('admin', [AdminController::class, 'show'])->name('admin');
    Route::post('admin/login', [AdminController::class, 'login'])->name('admin.login');
    Route::post('admin/logout', [AdminController::class, 'logout'])->name('admin.logout');
});

// Iframe APIs: authenticated by the encrypted context token only (no session, so no cookie to forge).
Route::prefix($prefix)->name('zid.')->middleware(ZidEmbeddedCsp::class)->group(function () {
    Route::get('embedded/api/me', [EmbeddedController::class, 'me'])->name('embedded.me');
    Route::get('embedded/api/export', [EmbeddedController::class, 'export'])->name('embedded.export');
});

// Webhooks: no session, no CSRF — authenticated by the shared header (App Market) or per-store Basic Auth (store events).
Route::prefix($prefix)->name('zid.')->group(function () {
    Route::post('webhooks/app', [WebhookController::class, 'app'])->name('webhooks.app');
    Route::get('health', [AdminController::class, 'health'])->name('health');   // stateless: Bearer token only
    Route::post('admin/rotate-webhooks', [AdminController::class, 'rotateWebhooks'])->name('admin.rotate');  // Bearer only
    Route::post('webhooks/store/v1/{event?}', [WebhookController::class, 'store'])
        ->where('event', '[a-z_]+(\.[a-z_]+)+')
        ->name('webhooks.store');
});
