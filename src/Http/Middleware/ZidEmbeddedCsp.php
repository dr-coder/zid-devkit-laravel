<?php

namespace ZidDevKit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Embedded apps render inside dashboard.zid.sa / web.zid.sa. Without frame-ancestors the iframe is blocked.
 * Add your own CDNs (fonts, scripts, API hosts) to the lists below as needed.
 */
class ZidEmbeddedCsp
{
    private const ZID = "*.zid.dev web.zid.sa dashboard.zid.sa";

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // In development against Zid Local (ZID_DASHBOARD_URL=http://localhost:4955/dashboard) the iframe parent is
        // that origin, so allow it too. On real Zid the dashboard origin is already in self::ZID.
        $zid = self::ZID;
        $dash = parse_url((string) config('zid.dashboard_url'));
        if (! empty($dash['host']) && ! str_ends_with($dash['host'], 'zid.sa')) {
            $zid .= ' '.($dash['scheme'] ?? 'http').'://'.$dash['host'].(isset($dash['port']) ? ':'.$dash['port'] : '');
        }

        $csp = implode('; ', [
            "default-src 'self' ".$zid,
            "script-src 'self' 'unsafe-inline' ".$zid,
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com ".$zid,
            "font-src 'self' data: https://fonts.gstatic.com ".$zid,
            "img-src 'self' data: https: ",
            "connect-src 'self' ".$zid,
            "frame-ancestors 'self' ".$zid,
        ]);

        $response->headers->set('Content-Security-Policy', $csp);
        $response->headers->remove('X-Frame-Options');   // would override frame-ancestors in some browsers

        return $response;
    }
}
