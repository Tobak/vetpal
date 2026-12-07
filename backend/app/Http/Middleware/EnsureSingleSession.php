<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SettingService;
use App\Support\SignOut;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * **One login per account** [285], while the site is set to it (the admin
 * panel's switch, `SettingService::SINGLE_SESSION`): signing in anywhere puts
 * out whoever was signed in before. The row carries the session that signed in
 * last (`users.session_id`, stamped by App\Services\AuthService::markSession)
 * and this turns away every session that is not it.
 *
 * It is the **older** session that goes, never the new one, which is the whole
 * shape of the feature: a vet at the clinic's second computer signs in and
 * carries on, and the machine they left signed in at home stops. Nothing is
 * refused at the door — a login always works — so nobody can be locked out by
 * a browser they no longer have.
 *
 * The answer is a 401 carrying a **reason** and not only a message: the app
 * sends a reader to the login page on any 401, and the one thing worth saying
 * here is *why* this one happened (`core/http.ts` → `?expired=elsewhere`).
 * That is also why the session is kept until this moment rather than deleted
 * at the other device's sign-in: a deleted session leaves the browser holding
 * it anonymous, and an anonymous request can be told nothing but «sign in».
 * The session is destroyed **here**, once it has been answered.
 *
 * Two kinds of session are not a second login and are let through:
 *   - an **administrator's**, for the same reason maintenance never shuts one
 *     out (App\Http\Middleware\EnsureNotInMaintenance): whoever can switch this
 *     on must not be able to lock themselves out of the panel with it, and an
 *     administrator has no clinic to share anyway;
 *   - an **impersonation** (App\Services\ImpersonationService), which is an
 *     administrator looking at an account and not that account signing in.
 *     Nothing stamps the row there, so without this the support session would
 *     be put out by the very first request it made.
 */
class EnsureSingleSession
{
    /** What the browser is told this 401 was about, so the login page can say it in words. */
    public const REASON = 'elsewhere';

    public function __construct(private SettingService $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $this->settings->singleSession()) {
            return $next($request); // not signed in (auth has already said so), or the site allows many
        }
        if ($user->is_admin || ! $request->hasSession() || $request->session()->has('impersonator_id')) {
            return $next($request);
        }
        $stamp = $user->session_id;
        if ($stamp === null || $stamp === $request->session()->getId()) {
            return $next($request); // this is the session that signed in last — or we stamped none
        }

        return $this->out($request);
    }

    /** Sign this session out and say what became of it. */
    private function out(Request $request): JsonResponse
    {
        // The clinic's login only: an owner's portal login in the same browser is
        // not the one that was signed in elsewhere (App\Support\SignOut).
        SignOut::from($request, 'web');
        $message = __('Your account was signed in on another device, so this session was ended.');

        return response()->json(['message' => $message, 'errors' => [$message], 'reason' => self::REASON], 401);
    }
}
