<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells the browser to drop everything it has cached of this site, on the
 * way in or the way out of an account (clinic and portal alike) — **once per
 * browser**.
 *
 * A file is never shown from the cache unasked any more (App\Support\SendsFiles),
 * but browsers still hold copies sent under the old rule — a year, unasked —
 * and on a shared computer those were shown to the next person at the desk.
 * Signing in or out is the moment the reader changes, so it is the moment the
 * cache goes. Cookies and storage are left alone: the session is ended by the
 * logout itself, and the language and the remembered screens are not anybody's.
 *
 * Once is enough, because nothing is cached under the old rule any more: after
 * one clear this browser holds no file a later one could take away. Sent at
 * every sign-in it cost every sign-in dearly — the whole site's cache goes,
 * the app's own year-cached bundle with it, so the page a login lands on
 * downloaded and compiled the app afresh, and Chrome holds the response until
 * the clear is done, which on a phone is seconds. So a cookie (COOKIE, not a
 * secret and not encrypted) says it was done, and while it is there nothing is
 * sent; a browser whose cookies are cleared is cleared once more.
 */
final class ClearCachedFiles
{
    /** Set beside the header: this browser has already dropped what it held. */
    public const COOKIE = 'vetpal_cache_cleared';

    /**
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public static function on(Request $request, Response $response): Response
    {
        if ($request->cookies->get(self::COOKIE) === '1') {
            return $response;
        }
        $response->headers->set('Clear-Site-Data', '"cache"');
        // Where the session's cookie is, so it reaches the app and the backend alike.
        $response->headers->setCookie(Cookie::create(self::COOKIE, '1', now()->addYears(5),
            (string) config('session.path', '/'), config('session.domain'),
            config('session.secure'), true, false, Cookie::SAMESITE_LAX));

        return $response;
    }
}
