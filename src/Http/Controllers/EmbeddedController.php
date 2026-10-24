<?php

namespace ZidDevKit\Laravel\Http\Controllers;

use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\EmbeddedContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\View\View;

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
        $token = (string) $request->query('token', '');
        $store = $token !== ''
            ? (Str::isUuid($token) ? ZidStore::active()->where('embedded_token', $token)->first() : null)
            : ZidStore::active()->find($request->session()->get('zid_store_id'));

        abort_unless($store, 403, __('zid::zid.errors.unknown_store'));

        $request->session()->put('zid_store_id', $store->id);

        $requested = strtolower(substr((string) $request->query('language', ''), 0, 2));   // ar, en, ar-sa, en-sa
        $language = in_array($requested, ['ar', 'en'], true) ? $requested : ($store->language ?: 'ar');
        app()->setLocale($language);

        return view('zid::embedded', [
            'store' => $store,
            'dir' => $language === 'ar' ? 'rtl' : 'ltr',
            'ctx' => EmbeddedContext::issue($store, $language),
        ]);
    }
}
