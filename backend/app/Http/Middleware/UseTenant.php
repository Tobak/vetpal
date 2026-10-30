<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in request reads and writes the clinic the signed-in user works
 * in (see App\Support\Tenant) — their own, or the one that invited them.
 *
 * This one line is where a login becomes a clinic, so it is the whole of
 * what a sub-user needs: every repository already goes through
 * Tenant::table() and Tenant::row(), and so follows it without knowing.
 */
class UseTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        return Tenant::act($request->user()->clinicId(), fn () => $next($request));
    }
}
