<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API responses are data only: nothing in them may run as a page, be framed
 * or be sniffed as another content type.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');
        // Data is never stored by the browser — except files (App\Support\SendsFiles), which
        // it may keep only to ask about: no-cache with an ETag, so every view is authorized.
        if (! $response->headers->hasCacheControlDirective('no-cache') || $response->getEtag() === null) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
