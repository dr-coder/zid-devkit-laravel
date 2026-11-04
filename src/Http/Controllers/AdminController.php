<?php

namespace ZidDevKit\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use ZidDevKit\Laravel\Models\ZidError;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;
use ZidDevKit\Laravel\Zid;

/**
 * Owner-only routes, enabled by ZID_ADMIN_TOKEN (404 while it is empty):
 *  - GET  /zid/health  JSON for uptime checks: Authorization: Bearer <token> or X-Zid-Admin-Token (stateless, no session)
 *  - GET  /zid/admin   bilingual console; the login form puts a hash of the token in the (httpOnly) session — never in a URL
 */
class AdminController extends Controller
{
    private const SESSION = 'zid_admin';

    private const HEADERS = [
        'Cache-Control' => 'no-store, private', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
    ];

    public function health(Request $request, Zid $zid): JsonResponse
    {
        $token = $this->token();
        $auth = (string) $request->header('Authorization', '');
        $given = (string) ($request->header('X-Zid-Admin-Token') ?: (str_starts_with(strtolower($auth), 'bearer ') ? trim(substr($auth, 7)) : ''));
        if ($given === '' || ! hash_equals($token, $given)) {
            return response()->json(['message' => 'unauthorized'], 401, ['Cache-Control' => 'no-store', 'WWW-Authenticate' => 'Bearer']);
        }

        return response()->json($zid->health(), 200, ['Cache-Control' => 'no-store']);
    }

    /** POST /zid/admin/rotate-webhooks — `zdk webhooks rotate`. Header token only (never the console session). */
    public function rotateWebhooks(Request $request, Zid $zid): JsonResponse
    {
        $token = $this->token();
        $auth = (string) $request->header('Authorization', '');
        $given = (string) ($request->header('X-Zid-Admin-Token') ?: (str_starts_with(strtolower($auth), 'bearer ') ? trim(substr($auth, 7)) : ''));
        if ($given === '' || ! hash_equals($token, $given)) {
            return response()->json(['message' => 'unauthorized'], 401, ['Cache-Control' => 'no-store', 'WWW-Authenticate' => 'Bearer']);
        }
        $ids = $request->json('store_ids');
        if ($ids !== null && (! is_array($ids) || $ids === [])) {
            return response()->json(['message' => 'store_ids must be a non-empty list (leave it out to rotate every store)'], 422);
        }
        $grace = $request->json('grace_hours');

        return response()->json($zid->rotateWebhookCredentials($ids === null ? null : array_map('intval', $ids),
            is_numeric($grace) ? (float) $grace : null), 200, ['Cache-Control' => 'no-store']);
    }

    public function show(Request $request, Zid $zid): Response
    {
        $token = $this->token();
        $lang = $this->lang($request);
        if (! $this->signedIn($request, $token)) {
            return response()->view('zid::admin-login', ['lang' => $lang, 'message' => null], 200, self::HEADERS);
        }
        $p = $request->query('page', '1');
        $page = is_string($p) && ctype_digit($p) ? max(1, (int) $p) : 1;
        $per = 100;
        $stores = ZidStore::query()->orderBy('store_id')->offset(($page - 1) * $per)->limit($per + 1)
            ->get(['store_id', 'name', 'status', 'subscription_status', 'plan_name', 'installed_at', 'uninstalled_at']);

        return response()->view('zid::admin', [
            'lang' => $lang,
            'health' => $zid->health(),
            'stores' => $stores->take($per),
            'page' => $page,
            'more' => $stores->count() > $per,
            'backlog' => ZidWebhookEvent::whereIn('status', ['pending', 'failed'])->orderByDesc('id')->limit(50)
                ->get(['id', 'event', 'store_id', 'status', 'error', 'created_at']),
            'errors' => ZidError::orderByDesc('id')->limit(50)->get(),
        ], 200, self::HEADERS);
    }

    public function login(Request $request): Response|RedirectResponse
    {
        $token = $this->token();
        $lang = in_array($request->input('lang'), ['ar', 'en'], true) ? $request->input('lang') : $this->lang($request);
        $key = 'zid-admin-login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->view('zid::admin-login', ['lang' => $lang, 'message' => 'slow'], 429, self::HEADERS);
        }
        $given = $request->input('token', '');
        if (! is_string($given) || ! hash_equals($token, $given)) {
            RateLimiter::hit($key, 60);
            Log::warning('Zid admin console: failed sign-in', ['ip' => $request->ip()]);

            return response()->view('zid::admin-login', ['lang' => $lang, 'message' => 'bad'], 401, self::HEADERS);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION, ['h' => $this->sessionHash($token), 'exp' => now()->addHours(12)->getTimestamp()]);

        return redirect()->route('zid.admin', ['lang' => $lang], 303)->withHeaders(self::HEADERS);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->token();
        $request->session()->forget(self::SESSION);
        $request->session()->regenerate();

        return redirect()->route('zid.admin', ['lang' => $request->input('lang') === 'en' ? 'en' : 'ar'], 303)->withHeaders(self::HEADERS);
    }

    private function token(): string
    {
        $token = (string) config('zid.admin_token');
        abort_if($token === '', 404);

        return $token;
    }

    private function signedIn(Request $request, string $token): bool
    {
        $s = $request->session()->get(self::SESSION);

        // a new admin token ends old sessions
        return is_array($s) && ($s['exp'] ?? 0) > time() && hash_equals($this->sessionHash($token), (string) ($s['h'] ?? ''));
    }

    private function sessionHash(string $token): string
    {
        return hash_hmac('sha256', 'zid-admin', $token);
    }

    private function lang(Request $request): string
    {
        $q = $request->query('lang', '');
        $q = is_string($q) ? $q : '';
        $lang = in_array($q, ['ar', 'en'], true) ? $q : (config('zid.default_language') === 'en' ? 'en' : 'ar');
        app()->setLocale($lang);

        return $lang;
    }
}
