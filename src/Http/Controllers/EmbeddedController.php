<?php

namespace ZidDevKit\Laravel\Http\Controllers;

use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\EmbeddedContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\View\View;
use ZidDevKit\Laravel\Zid;

/**
 * Application URL for embedded apps: Zid loads it in an iframe as  /zid/embedded?token=<uuid>&language=ar|en
 * The UUID is a bearer lookup key — resolve the store server-side, never expose Zid tokens to the browser.
 * Routes using this need the ZidEmbeddedCsp middleware (frame-ancestors). Don't rely on the session cookie inside the
 * iframe (Safari drops it): pages get an encrypted context token ($ctx) to send back with every POST/fetch.
 */
class EmbeddedController extends Controller
{
    public function show(Request $request): View
    {
        $token = $request->query('token', '');
        abort_unless(is_string($token), 403, __('zid::zid.errors.unknown_store'));   // ?token[]=… / ?token[$ne]=…
        $store = $token !== ''
            ? (Str::isUuid($token) ? ZidStore::active()->where('embedded_token', $token)->first() : null)
            : ZidStore::active()->find($request->session()->get('zid_store_id'));

        abort_unless($store, 403, __('zid::zid.errors.unknown_store'));

        $request->session()->put('zid_store_id', $store->id);

        $lang = $request->query('language', '');
        $requested = is_string($lang) ? strtolower(substr($lang, 0, 2)) : '';   // ar, en, ar-sa, en-sa
        $language = in_array($requested, ['ar', 'en'], true) ? $requested : ($store->language ?: 'ar');
        app()->setLocale($language);

        return view('zid::embedded', [
            'store' => $store,
            'dir' => $language === 'ar' ? 'rtl' : 'ltr',
            'ctx' => EmbeddedContext::issue($store, $language),
        ]);
    }

    /** GET /zid/embedded/api/me — the store behind the iframe context token (X-Zid-Context header or _ctx). */
    public function me(Request $request, Zid $zid): JsonResponse
    {
        $store = $zid->embeddedStore($request);
        if (! $store) {
            return response()->json(['message' => 'unknown store'], 401);
        }

        return response()->json(['store_id' => $store->store_id, 'name' => $store->name, 'subscription' => $store->subscription_status]);
    }

    /** GET /zid/embedded/api/export — PDPL data portability, authenticated exactly like /me. */
    public function export(Request $request, Zid $zid): JsonResponse
    {
        $store = $zid->embeddedStore($request);
        if (! $store) {
            return response()->json(['message' => 'unknown store'], 401);
        }

        return response()->json($zid->exportStore($store->store_id), 200, [
            'Content-Disposition' => 'attachment; filename="zid-store-'.$store->store_id.'-export.json"',
            'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
