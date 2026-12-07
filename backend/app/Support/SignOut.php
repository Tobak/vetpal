<?php

namespace App\Support;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signing a browser out of **one** of its two logins.
 *
 * One address may be both a clinic's login (`users`, the 'web' guard) and an
 * owner's (`portal_users`, the 'portal' guard), each with its own password —
 * a vet who takes their own dog to a colleague. Under one name
 * (`vetpal.net/portal`, `localhost/vetpal/portal`) the two share the session
 * cookie, so a browser can be signed in as both at once. Ending the whole session
 * on sign-out, as each side used to, signed the reader out of the other as
 * well: here the session is ended only when nothing else is signed in on it,
 * and otherwise only this guard's login leaves it — with a new CSRF token, as
 * a sign-out always gets.
 */
final class SignOut
{
    /** Every guard a browser's session can hold a login of. */
    public const GUARDS = ['web', 'portal'];

    public static function from(Request $request, string $guard): void
    {
        Auth::guard($guard)->logout();
        if (! $request->hasSession()) {
            return;
        }
        $session = $request->session();
        if (! self::otherSignedIn($request, $guard)) {
            $session->invalidate();
        }
        $session->regenerateToken();
    }

    /** Whether the session still holds a login of a guard other than this one. */
    public static function otherSignedIn(Request $request, string $guard): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        foreach (self::GUARDS as $other) {
            $named = $other === $guard ? null : Auth::guard($other);
            if ($named instanceof SessionGuard && $request->session()->has($named->getName())) {
                return true;
            }
        }

        return false;
    }
}
