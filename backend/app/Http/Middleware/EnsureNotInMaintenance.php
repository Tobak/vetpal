<?php

namespace App\Http\Middleware;

use App\Exceptions\RecordException;
use App\Services\SettingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While the site is in maintenance (set by an administrator, App\Services\SettingService)
 * the clinic API answers 503 — an open tab can't go on writing. Administrators are
 * not stopped, or nobody could switch maintenance off again; and every account keeps
 * /user and /logout, so the app can still tell who it is and show the maintenance
 * page rather than an error.
 */
class EnsureNotInMaintenance
{
    public function __construct(private SettingService $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_admin || ! $this->settings->maintenance() || $request->is('api/user', 'api/logout')) {
            return $next($request);
        }

        throw new RecordException([__('VetPal is being maintained right now. Please try again shortly.')], 503);
    }
}
