<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A clinic whose subscription has ended: it cancelled, the period it had paid
 * for has run out (App\Services\SubscriptionService), and from that day its own
 * API answers 403 and the app shows it the page it is held at
 * (core/stopped.ts). Nothing at all is charged after it, and its records are
 * kept for a while and then deleted.
 *
 * What stays open is what it needs to come back, and nothing else:
 *
 *   /user, /logout        so the app can still tell who it is and sign out
 *   /meta                 the table definitions every guarded route resolves
 *   /user/*               the person's own name, password and language, and
 *                         the owner's money — the plans, the orders and the
 *                         bills, which are the way back
 *   /support              writing to us, which a stopped clinic may well need
 *   /impersonate/*        an administrator returning to their own account
 *
 * It asks the CLINIC, not the row: the end closes the clinic, so the
 * colleagues invited into it are turned away with the account holder — the
 * same reason EnsureActiveAccount asks both. An administrator is never
 * stopped (they have no clinic of their own), and neither is a session
 * viewing an account from the admin panel: support has to be able to look
 * inside a closed clinic without buying it a plan first.
 *
 * The export is not on that list on purpose: a clinic downloads everything
 * while it is still working — which it is until the last day of the period it
 * paid for — and after that the way back to its data is a plan.
 */
class EnsureClinicOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null
            || $request->is('api/user', 'api/user/*', 'api/logout', 'api/meta', 'api/support', 'api/impersonate/*')
            || $user->is_admin
            || ($request->hasSession() && $request->session()->has('impersonator_id'))) {
            return $next($request);
        }
        if (SubscriptionService::ended($user->clinicRow())) {
            throw new RecordException([__('This clinic\'s subscription has ended. Choose a plan to work in VetPal again.')], 403);
        }

        return $next($request);
    }
}
