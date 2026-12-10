<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/**
 * Sanctum's own "is this our browser?", with the one case it answers wrongly
 * put right: **a request that carries our session cookie is our browser,
 * whatever its `Referer` says**.
 *
 * Sanctum works the question out from the `Referer` or `Origin` header alone
 * (`fromFrontend`), and a request with **neither** is taken for an API client
 * holding a token: no cookies are decrypted, no session is started, and
 * `auth:sanctum`/`auth:portal` therefore answer 401 — the signed-in reader's
 * own cookie sitting unread in the request. For every call the app makes
 * itself that is right and never shows, since an XHR always carries one of
 * the two headers. It is the **links** that break, and they are the whole of
 * what this is about:
 *
 *   `GET /api/portal/files/{id}` — a document a vet shared, opened in a new
 *     tab (`portal/portal-files.ts`)
 *   `GET /api/attachments/{id}/file` — the clinic's own, the same way
 *     (`shared/attachments.ts`)
 *   `GET /api/export`, `GET /api/import/template/{table}` — a download link
 *   the two photo addresses, which are `<img src>` and so normally do send a
 *     referrer
 *
 * A browser sends no referrer for such a navigation far more often than it
 * looks: a link opened from the installed app's own window into the system
 * browser, «open in new tab» from a long press, a tap on an address pasted
 * out of a message. On a phone that is most of them, and an owner reading
 * their pet's records was shown `{"message":"Unauthenticated."}` where the PDF
 * should have been — while the list it was linked from had loaded perfectly,
 * being an XHR with a referrer.
 *
 * The cookie is the honest test, and a narrower one than the headers: it is
 * `SameSite=Lax` (Sanctum pins that itself, `configureSecureCookieSessions`),
 * so a browser only ever sends it to us from our own pages or on a top-level
 * navigation somebody made on purpose — never from another site's script, its
 * images or its forms. So nothing reaches a session here that could not
 * already reach one by adding a `Referer` header, which anything but a browser
 * can do freely; what changes is only that the reader's **own** tab is no
 * longer the one request we refuse. Writes are untouched either way: being
 * stateful is what puts `PreventRequestForgery` in the way of them, and a
 * session cookie with neither a CSRF token nor the browser's own
 * `Sec-Fetch-Site: same-origin` behind it is a 419 exactly as before.
 *
 * It replaces Sanctum's middleware in the `api` group in its own place
 * (`bootstrap/app.php`), so the order of everything around it is as it was.
 */
class StatefulApi extends EnsureFrontendRequestsAreStateful
{
    /**
     * @param  Request  $request
     */
    public static function fromFrontend($request): bool
    {
        return parent::fromFrontend($request)
            || $request->hasCookie((string) config('session.cookie'));
    }
}
