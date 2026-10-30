<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A deactivated account (by an administrator) is turned away — also a session
 * that was open before.
 *
 * The clinic is asked as well as the person: deactivating an account closes
 * the clinic, so the colleagues invited into it are turned away too. Without
 * that the account holder would be locked out while their staff carried on
 * working in the very records that were closed.
 */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && (! $user->active || ! $user->clinicRow()->active)) {
            throw new RecordException([__('This account is deactivated. Contact us to activate it.')], 403);
        }

        return $next($request);
    }
}
