<?php

namespace ZidDevKit\Laravel;

use ZidDevKit\Laravel\Models\ZidStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OAuth 2.0 Authorization Code flow against oauth.zid.sa.
 * - No PKCE (confidential client). Scopes are set in the Partner Dashboard, not in the URL.
 * - The code lives 10 minutes and is single-use: exchange it inside the callback request.
 * - Refresh ROTATES the refresh token: persist the whole set atomically, one refresh per store at a time.
 */
class ZidOAuth
{
    public function authorizeUrl(string $state): string
    {
        return rtrim(config('zid.oauth_url'), '/').'/oauth/authorize?'.http_build_query([
            'client_id' => config('zid.client_id'),
            'redirect_uri' => config('zid.redirect_uri'),
            'response_type' => 'code',
            'state' => $state,
        ]);
    }

    /** @return array{authorization:string, access_token:string, refresh_token:string, expires_in:int} */
    public function exchangeCode(string $code): array
    {
        return $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => config('zid.client_id'),
            'client_secret' => config('zid.client_secret'),
            'redirect_uri' => config('zid.redirect_uri'),
            'code' => $code,
        ]);
    }

    /**
     * Refresh a store's tokens under a per-store lock. Safe to call from jobs, commands and the client's 401 path.
     * Returns false if the refresh token was rejected (merchant must reauthorize / app uninstalled).
     */
    public function refresh(ZidStore $store): bool
    {
        $lock = Cache::lock("zid:refresh:{$store->store_id}", 30);

        $failed = $store->authorization_token; // the token the caller just saw rejected

        return (bool) $lock->block(15, function () use ($store, $failed) {
            $store->refresh(); // another worker may have refreshed while we waited
            if ($store->authorization_token !== $failed) {
                return true;   // already rotated by someone else — use the new tokens
            }

            try {
                $tokens = $this->tokenRequest([
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $store->refresh_token,
                    'client_id' => config('zid.client_id'),
                    'client_secret' => config('zid.client_secret'),
                    'redirect_uri' => config('zid.redirect_uri'),
                ]);
            } catch (\Throwable $e) {
                app(Zid::class)->recordError('refresh', $store->store_id, $e instanceof ZidApiException ? $e->status : 0, 'POST /oauth/token', null, $e);
                if ($e instanceof ZidApiException && $e->status === 400) {          // Zid returns 400 for a bad/expired refresh token
                    $store->forceFill(['status' => 'reauthorize'])->save();

                    return false;
                }
                throw $e;
            }

            DB::transaction(fn () => $this->saveTokens($store, $tokens));

            return true;
        });
    }

    public function saveTokens(ZidStore $store, array $tokens): ZidStore
    {
        $store->forceFill([
            'authorization_token' => $tokens['authorization'],   // -> Authorization: Bearer
            'manager_token' => $tokens['access_token'],          // -> X-Manager-Token
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 0)),
            'refreshed_at' => now(),
        ])->save();

        return $store;
    }

    /**
     * POST /oauth/token. During a client secret rotation (ZID_CLIENT_SECRET_PREVIOUS) a request Zid refuses as an unknown client
     * is sent once more with the previous secret — client authentication fails before the grant is used, so no refresh token is burnt.
     */
    private function tokenRequest(array $form): array
    {
        $send = fn (array $f) => Http::asForm()            // form-encoded body, never query string
            ->acceptJson()
            ->timeout(20)
            ->retry(2, 500, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException, throw: false)
            ->post(rtrim(config('zid.oauth_url'), '/').'/oauth/token', $f);

        $response = $send($form);
        $previous = (string) config('zid.client_secret_previous');
        $badClient = $response->status() === 401 || data_get($response->json(), 'error') === 'invalid_client';
        if ($badClient && $previous !== '' && $previous !== ($form['client_secret'] ?? null)) {
            $response = $send(['client_secret' => $previous] + $form);
            if ($response->successful()) {
                Log::warning('Zid accepted ZID_CLIENT_SECRET_PREVIOUS, not ZID_CLIENT_SECRET: finish the secret rotation in the Partner Dashboard');
            }
        }

        $json = $response->json() ?? [];
        if ($response->failed() || ! isset($json['authorization'], $json['access_token'])) {
            throw ZidApiException::fromResponse($response, 'POST', '/oauth/token');
        }

        return $json;
    }
}
