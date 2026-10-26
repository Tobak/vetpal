<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A signed-in request reads and writes the signed-in user's clinic (see App\Support\Tenant). */
class UseTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        return Tenant::act((int) $request->user()->id, fn () => $next($request));
    }
}
