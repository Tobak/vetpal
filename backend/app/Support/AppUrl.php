<?php

namespace App\Support;

/**
 * A link to a page of the Angular app, for the few things read outside it —
 * at the moment the one-time link in an owner's confirmation message
 * (App\Services\OwnerEmailService).
 *
 * One checkout serves the app at two addresses (vetpal.net and, on the
 * developer's XAMPP, localhost/vetpal/), so where it lives can't be written
 * into the config: the same .env serves both. What tells them apart is the
 * request itself. The app always calls the API below its own base href —
 * "…/backend/public/api/…" (frontend/src/app/core/api.ts) — so everything in
 * front of that "/backend/public" is the app's base, whichever address the
 * clinic is working on:
 *
 *   https://vetpal.net/backend/public/api/records/owners      →  https://vetpal.net/
 *   http://localhost/vetpal/backend/public/api/records/owners →  http://localhost/vetpal/
 *
 * With no such request to go by (a command, a test), APP_URL is read the same
 * way — it points at the API too — and APP_BASE below the host is the last
 * resort.
 *
 * The owners' **portal** is the one page that is not read by the clinic, and
 * so the one address that cannot be worked out from the request: an owner is
 * written to by whichever clinic saved their row, and a practice working on
 * the developer's XAMPP (or on any address that is not the live one) would
 * otherwise send them a link into a site they cannot reach. So PORTAL_URL
 * (config `app.portal_url`) says where the portal is, once, for every message
 * an owner is sent; left empty it is worked out as everything else here is,
 * which is what keeps the tests and a local run honest.
 */
final class AppUrl
{
    /** Where the owners' portal sits inside the app, when nothing says otherwise. */
    public const PORTAL = 'portal';

    /** Where the pages of the app are served from, ending in a slash. */
    public static function base(): string
    {
        foreach ([request()->fullUrl(), (string) config('app.url')] as $url) {
            $cut = mb_strpos($url, '/backend/public');
            if ($cut !== false) {
                return mb_substr($url, 0, $cut).'/';
            }
        }
        // Nothing pointing at the API: the host we know of, and the base path the app is built with.
        $host = rtrim((string) preg_replace('#^(https?://[^/]+).*$#', '$1', (string) config('app.url')), '/');

        return $host.'/'.ltrim((string) config('app.base'), '/');
    }

    /** That base, plus a page of the app ("confirm-email/abc123…"). */
    public static function page(string $path): string
    {
        return self::base().ltrim($path, '/');
    }

    /**
     * The owners' portal, plus a page of it ("password/abc123…") — PORTAL_URL
     * where one is set, else the portal below the app's own base.
     */
    public static function portal(string $path = ''): string
    {
        $set = trim((string) config('app.portal_url'));
        $base = rtrim($set !== '' ? $set : self::page(self::PORTAL), '/');
        $path = ltrim($path, '/');

        // The portal itself is a page of its own, so it keeps no trailing slash either.
        return $path === '' ? $base : $base.'/'.$path;
    }
}
