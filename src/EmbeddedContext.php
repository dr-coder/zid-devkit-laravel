<?php

namespace ZidDevKit\Laravel;

use ZidDevKit\Laravel\Models\ZidStore;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Cookie-free authentication for pages inside the Zid dashboard iframe (and, for non-embedded installs, for your own pages:
 * the token is then bound to the install — installed_at — instead of the embedded UUID).
 *
 * The iframe is a third-party context: Safari (and any browser blocking third-party cookies) drops the
 * session cookie, so a session/CSRF-based form POST fails with 419. Instead the page carries a short-lived,
 * encrypted context token (APP_KEY) bound to the store AND its current embedded UUID — so an uninstall or
 * reinstall (new UUID) invalidates it. Routes authenticated by this token must not also accept the session,
 * which is what makes excluding them from CSRF safe.
 */
class EmbeddedContext
{
    public static function issue(ZidStore $store, string $language): string
    {
        return Crypt::encryptString(json_encode([
            'sid' => $store->id,
            'emb' => hash('sha256', (string) $store->embedded_token),
            'gen' => $store->installed_at?->getTimestamp(),   // non-embedded installs: bound to this install
            'lang' => $language,
            'exp' => now()->addMinutes((int) config('zid.embedded_context_ttl', 480))->getTimestamp(),
        ]));
    }

    /** @return array{0: ZidStore, 1: string}|null [store, language] */
    public static function resolve(?string $token): ?array
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($token), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($data) || ($data['exp'] ?? 0) < time()) {
            return null;
        }

        $store = ZidStore::active()->find($data['sid'] ?? 0);
        if (! $store) {
            return null;
        }
        if ($store->embedded_token) {
            if (! hash_equals(hash('sha256', $store->embedded_token), (string) ($data['emb'] ?? ''))) {
                return null;
            }
        } elseif (! hash_equals(hash('sha256', ''), (string) ($data['emb'] ?? ''))
            || ! array_key_exists('gen', $data) || $data['gen'] !== $store->installed_at?->getTimestamp()) {
            return null;   // non-embedded install (no UUID): the token must come from this very install
        }

        return [$store, in_array($data['lang'] ?? null, ['ar', 'en'], true) ? $data['lang'] : ($store->language ?: 'ar')];
    }
}
