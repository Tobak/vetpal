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
 */
final class AppUrl
{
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
}
