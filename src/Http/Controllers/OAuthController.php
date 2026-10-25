<?php

namespace ZidDevKit\Laravel\Http\Controllers;

use ZidDevKit\Laravel\Events\ZidEvent;
use ZidDevKit\Laravel\Jobs\RegisterStoreWebhooks;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\ZidApiException;
use ZidDevKit\Laravel\ZidOAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Install flow. Reviewers check that OAuth starts the instant the merchant clicks "Activate":
 * the Application/Redirection URL must land on redirect() below — no signup form, no homepage,
 * no asking for store id or tokens. Re-approval after a scope change must UPDATE the same store.
 */
class OAuthController extends Controller
{
    public function __construct(private readonly ZidOAuth $oauth) {}

    /** GET /zid/oauth/redirect — set as the app's Redirection URL in the Partner Dashboard. */
    public function redirect(Request $request): RedirectResponse
    {
        $state = Str::random(40);
        $request->session()->put('zid_oauth_state', $state);

        return redirect()->away($this->oauth->authorizeUrl($state));
    }

    /** GET /zid/oauth/callback — set as the app's Callback URL. */
    public function callback(Request $request): RedirectResponse
    {
        $expected = $request->session()->pull('zid_oauth_state');
        $given = $request->query('state');
        // If this browser started the flow (session holds a state), the callback must carry the same state.
        // Installs Zid starts itself arrive with no session state; they are completed without session binding.
        if (is_string($expected) && $expected !== ''
            && (! is_string($given) || ! hash_equals($expected, $given))) {
            abort(403, __('zid::zid.errors.state_mismatch'));
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            abort(400, __('zid::zid.errors.missing_code'));
        }

        try {
            $tokens = $this->oauth->exchangeCode($code);   // synchronous: the code expires in 10 minutes and is single-use
            $storeData = $this->fetchStore($tokens);
            $language = $this->fetchLanguage($tokens);
        } catch (ZidApiException $e) {
            Log::warning('Zid OAuth failed', ['status' => $e->status, 'code' => $e->zidCode, 'request_id' => $e->requestId]);
            app(\ZidDevKit\Laravel\Zid::class)->recordError('install', null, $e->status, 'oauth/callback', null, $e);

            return redirect()->route('zid.install.failed');
        }

        $storeId = (int) data_get($storeData, 'id');
        abort_if($storeId === 0, 502, __('zid::zid.errors.no_store'));

        [$store, $replaceWebhooks] = DB::transaction(function () use ($storeId, $storeData, $language, $tokens) {
            $store = ZidStore::firstOrNew(['store_id' => $storeId]);
            // APP_KEY changed since the last install? Old ciphertexts can't be read (nor re-saved): drop them.
            $store->clearUnreadableSecrets();
            $wasActive = $store->exists && $store->isActive();
            $store->fill([
                'store_uuid' => data_get($storeData, 'uuid'),
                'name' => data_get($storeData, 'title'),
                'url' => data_get($storeData, 'url'),
                'email' => data_get($storeData, 'email'),
                'language' => $language,
                'status' => 'active',
                'uninstalled_at' => null,
            ]);
            if (! $wasActive) {
                $store->installed_at = now();
                // A reinstall means Zid let the merchant activate again (paid apps can't be activated without
                // a subscription), so a stale expired/refunded/suspended state must not lock them out.
                if (in_array($store->subscription_status, ['expired', 'refunded', 'suspended'], true)) {
                    $store->subscription_status = null;
                }
            }
            // Fresh webhook credentials when there are none or they can no longer be read. Zid still holds the old
            // ones for an existing store, so its webhooks are then replaced, not just topped up.
            $replace = false;
            if (! $store->webhook_username || (string) $store->webhook_password === '') {
                $replace = (bool) $store->webhook_username;
                $store->webhook_username = 'zid_'.$storeId;
                $store->webhook_password = Str::random(48);
                $store->webhook_password_previous = null;
                $store->webhook_password_previous_until = null;
            }

            return [app(ZidOAuth::class)->saveTokens($store, $tokens), $replace];
        });

        RegisterStoreWebhooks::dispatch($store->id, $replaceWebhooks)->afterCommit();
        ZidEvent::fire('install', 'app.installed', $store, $storeData);

        if (config('zid.embedded')) {
            try {
                return $this->toEmbedded($store);
            } catch (ZidApiException $e) {
                // Usually the embedded_apps_tokens_write scope is missing from the app's scopes.
                Log::warning('Zid embedded token registration failed', ['store_id' => $store->store_id, 'status' => $e->status, 'code' => $e->zidCode, 'request_id' => $e->requestId]);
                app(\ZidDevKit\Laravel\Zid::class)->recordError('install', $store->store_id, $e->status, 'POST /managers/embedded-apps-token', null, $e);

                return redirect()->route('zid.install.failed');
            }
        }

        // Non-embedded app: log the merchant into your own UI keyed by store, never by email.
        $request->session()->put('zid_store_id', $store->id);

        $after = config('zid.after_install');

        return $after ? redirect()->to($after) : redirect()->route('zid.home');
    }

    /**
     * No store id in the token response — ask the Account API which store this is.
     * GET /v1/managers/account/store (scope third_store_details_read) → store{id, uuid, title, email, url, timezone}.
     * Zid retired GET v1/managers/profile on 30 Sep 2026; don't use the old profile endpoints for this.
     */
    private function fetchStore(array $tokens): array
    {
        return (array) data_get($this->accountGet($tokens, '/managers/account/store'), 'store', []);
    }

    /** Store default language from /account/store/localization (same scope); falls back to config. */
    private function fetchLanguage(array $tokens): string
    {
        try {
            $lang = data_get($this->accountGet($tokens, '/managers/account/store/localization'), 'localization.language');
        } catch (ZidApiException) {
            $lang = null;
        }
        $lang = is_string($lang) ? strtolower(substr($lang, 0, 2)) : null;

        return in_array($lang, ['ar', 'en'], true) ? $lang : config('zid.default_language', 'ar');
    }

    private function accountGet(array $tokens, string $path): array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$tokens['authorization'],
            'X-Manager-Token' => $tokens['access_token'],
            'Accept-Language' => config('zid.default_language', 'ar'),
        ])->acceptJson()->timeout(20)->get(rtrim(config('zid.api_url'), '/').$path);

        if ($response->failed()) {
            throw ZidApiException::fromResponse($response, 'GET', $path);
        }

        return $response->json() ?? [];
    }

    /** Register a fresh UUID lookup token with Zid, then send the merchant to the iframe inside their dashboard. */
    private function toEmbedded(ZidStore $store): RedirectResponse
    {
        $uuid = (string) Str::uuid();
        $store->zid()->post('/managers/embedded-apps-token', ['token' => $uuid]);
        $store->forceFill(['embedded_token' => $uuid])->save();

        $lang = $store->language === 'en' ? 'en-sa' : 'ar-sa';

        return redirect()->away(sprintf(
            '%s/%s/stores/%d/apps/%s/embedded',
            rtrim(config('zid.dashboard_url'), '/'), $lang, $store->store_id, config('zid.app_id')
        ));
    }
}
