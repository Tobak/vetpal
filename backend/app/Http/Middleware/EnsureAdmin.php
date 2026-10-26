<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The administration pages: only for administrators (users.is_admin, set by `php artisan vetpal:admin`). */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_admin) {
            throw new RecordException([__('Only administrators can do this.')], 403);
        }

        return $next($request);
    }
}
