<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use App\Models\PortalUser;
use App\Services\PortalAuthService;
use App\Support\SignOut;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A portal session that began before the account's password was last set is
 * turned away — which is how changing or resetting a password signs the other
 * devices out, and what makes the reset link worth having: whoever was signed
 * in on a borrowed phone is out the moment the owner sets a new password.
 *
 * The clinic's side does this by deleting the other `sessions` rows
 * (App\Repositories\UserRepository::endOtherSessions). That cannot work here:
 * Laravel writes sessions.user_id from the **default** guard only, so a portal
 * session leaves it null and can never be found in that table again. So the
 * session carries the moment it began (PortalAuthService::SINCE) and the row
 * carries the moment the password was set, and this compares the two.
 *
 * A session with no such moment at all is an old one from before the stamp
 * existed, or one nothing signed in: it is turned away too, the whole point
 * being that only a session we stamped ourselves is let through.
 */
class EnsurePortalSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('portal')->user();
        if (! $user instanceof PortalUser) {
            return $next($request); // not signed in: auth:portal has already said so
        }
        $since = $request->hasSession() ? $request->session()->get(PortalAuthService::SINCE) : null;
        if (! is_string($since) || $since === '' || $this->before($since, $user->password_set_at)) {
            // The portal's login only: the same browser's clinic login has a
            // password of its own, which nobody changed (App\Support\SignOut).
            PortalAuthService::forgetSession($request);
            SignOut::from($request, 'portal');
            throw new RecordException([__('Your password was changed. Please sign in again.')], 401);
        }

        return $next($request);
    }

    /**
     * Whether this session began before the password was set.
     *
     * Both are compared **to the second**, which is all the column holds: a
     * session stamped in the same second as the password was set is the session
     * that set it, and anything finer is noise rather than an answer.
     */
    private function before(string $since, mixed $passwordSetAt): bool
    {
        if ($passwordSetAt === null) {
            return false; // no password moment: nothing to be older than
        }

        return CarbonImmutable::parse($since)->startOfSecond()
            ->lessThan(CarbonImmutable::parse((string) $passwordSetAt)->startOfSecond());
    }
}
