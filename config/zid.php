<?php

/*
|--------------------------------------------------------------------------
| Zid app configuration
|--------------------------------------------------------------------------
| Values come from the Partner Dashboard (partner.zid.sa → My Apps → your app).
| Never hardcode them; reviewers reject apps with hardcoded values.
*/

return [
    'client_id' => env('ZID_CLIENT_ID'),
    'client_secret' => env('ZID_CLIENT_SECRET'),
    // Zero-downtime rotation: while set, a token request Zid refuses as an unknown client is retried once with this secret.
    'client_secret_previous' => env('ZID_CLIENT_SECRET_PREVIOUS'),
    'app_id' => env('ZID_APP_ID'),          // numeric app id from the dashboard URL (used for embedded redirect + webhook original_id)

    // Must match the Callback URL registered in the dashboard EXACTLY (scheme, host, path, trailing slash).
    'redirect_uri' => env('ZID_REDIRECT_URI', rtrim(env('APP_URL', ''), '/').'/zid/oauth/callback'),

    'oauth_url' => env('ZID_OAUTH_URL', 'https://oauth.zid.sa'),
    'api_url' => env('ZID_API_URL', 'https://api.zid.sa/v1'),
    'dashboard_url' => env('ZID_DASHBOARD_URL', 'https://web.zid.sa'),

    // Embedded app (iframe inside the merchant dashboard). Requires the embedded_apps_tokens_write scope.
    'embedded' => (bool) env('ZID_EMBEDDED', false),

    // Shared secret you also put as a custom header in Partner Dashboard → app → Webhooks (App Market events).
    'app_events_header' => env('ZID_APP_EVENTS_HEADER', 'X-Zid-App-Secret'),
    'app_events_secret' => env('ZID_APP_EVENTS_SECRET'),
    // While you change the header secret in the Partner Dashboard, the previous value is accepted too. Remove it afterwards.
    'app_events_secret_previous' => env('ZID_APP_EVENTS_SECRET_PREVIOUS'),

    // `php artisan zid:rotate-webhooks`: hours the previous per-store webhook password keeps working after a rotation.
    'webhook_rotation_grace_hours' => (float) env('ZID_WEBHOOK_ROTATION_GRACE_HOURS', 24),

    // Owner-only /zid/health (JSON) and /zid/admin (console). Both answer 404 while this is empty. Use a long random value.
    'admin_token' => env('ZID_ADMIN_TOKEN'),

    // Store webhooks this app subscribes to after install. Keep it to what your features actually use.
    // Each event is registered to its own URL: /zid/webhooks/store/v1/{event} (Zid sends no event header).
    'store_webhooks' => array_values(array_filter(array_map('trim', explode(',', env('ZID_STORE_WEBHOOKS', 'order.create,order.status.update'))))),

    // Optional per-event conditions (only order.create / order.status.update support them).
    // Condition status spelling: new|preparing|ready|inDelivery|delivered|cancelled. Re-check in code anyway.
    'store_webhook_conditions' => [
        // 'order.status.update' => ['status' => 'inDelivery'],
    ],

    // Lifetime (minutes) of the encrypted context token embedded pages use instead of a session cookie.
    'embedded_context_ttl' => (int) env('ZID_EMBEDDED_CONTEXT_TTL', 480),

    // Rate limit: Zid allows 60 requests/minute per app per store. Stay a little under.
    'rate_limit_per_minute' => (int) env('ZID_RATE_LIMIT', 55),

    // Proactive refresh window: refresh tokens that expire within this many days, and any refresh_token older than this many days.
    'refresh_before_days' => (int) env('ZID_REFRESH_BEFORE_DAYS', 45),
    'refresh_token_max_age_days' => (int) env('ZID_REFRESH_TOKEN_MAX_AGE_DAYS', 300), // refresh_token lives 1 year

    'default_language' => env('ZID_DEFAULT_LANGUAGE', 'ar'),

    // Package routes (/zid/oauth/*, /zid/embedded, /zid/webhooks/*). Turn off to register them yourself
    // (copy vendor/zid-devkit/laravel/routes/zid.php). The prefix becomes part of every URL you give Zid.
    'routes' => (bool) env('ZID_ROUTES', true),
    'prefix' => env('ZID_ROUTE_PREFIX', 'zid'),

    // Non-embedded apps: where the merchant lands after install (a URL in your app). Default: the package page /zid/home.
    'after_install' => env('ZID_AFTER_INSTALL'),

    // Schedule zid:refresh-tokens daily (needs the Laravel scheduler running: php artisan schedule:work / cron).
    'schedule_refresh' => (bool) env('ZID_SCHEDULE_REFRESH', true),

    // Handled webhook events are deleted after this many days (model:prune, scheduled daily with the refresh).
    'keep_events_days' => (int) env('ZID_KEEP_EVENTS_DAYS', 30),

    // Recorded failures (zid_errors: API errors, 429s, refresh, webhook handlers…) are deleted after this many days.
    'keep_errors_days' => (int) env('ZID_KEEP_ERRORS_DAYS', 30),

    // PDPL: days after an uninstall before the store's data is deleted (zid:purge, scheduled daily). A reinstall before then keeps it.
    'retention_days' => (int) env('ZID_RETENTION_DAYS', 30),

    // Required since 17 Jul 2026: a visible, working in-app support channel (chat, form or ticket link).
    'support_url' => env('ZID_SUPPORT_URL'),
];
