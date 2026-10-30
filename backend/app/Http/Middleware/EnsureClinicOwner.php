<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What belongs to the account holder rather than to whoever is working in
 * the clinic today: the money (its plan, the space it buys, its SMS
 * packages, what it is charged) and its people (who may sign in at all).
 *
 * A colleague invited into a clinic (App\Services\ClinicUserService) gets
 * all of its work and none of this — they can't raise the clinic's bill or
 * hand out access to it. Their own name, password and language are theirs
 * and stay open to them.
 */
class EnsureClinicOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isOwner()) {
            throw new RecordException([__('Only the clinic\'s owner can do this.')], 403);
        }

        return $next($request);
    }
}
