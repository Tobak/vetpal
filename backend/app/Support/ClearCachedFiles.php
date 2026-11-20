<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Response;

/**
 * Tells the browser to drop everything it has cached of this site, on the
 * way in and the way out of an account (clinic and portal alike).
 *
 * A file is never shown from the cache unasked any more (App\Support\SendsFiles),
 * but browsers still hold copies sent under the old rule — a year, unasked —
 * and on a shared computer those were shown to the next person at the desk.
 * Signing in or out is the moment the reader changes, so it is the moment the
 * cache goes. Cookies and storage are left alone: the session is ended by the
 * logout itself, and the language and the remembered screens are not anybody's.
 */
final class ClearCachedFiles
{
    /**
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public static function on(Response $response): Response
    {
        $response->headers->set('Clear-Site-Data', '"cache"');

        return $response;
    }
}
