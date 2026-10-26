<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A deactivated account (by an administrator) is turned away — also a session that was open before. */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->active) {
            throw new RecordException([__('This account is deactivated. Contact us to activate it.')], 403);
        }

        return $next($request);
    }
}
