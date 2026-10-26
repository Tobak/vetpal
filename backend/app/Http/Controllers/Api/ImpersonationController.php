<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ImpersonationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Starting and ending an admin "log in as account" session. The token is
 * minted by the admin panel (AdminController::impersonate); the rules and the
 * audit trail live in App\Services\ImpersonationService.
 *
 *   POST /impersonate/start  {token}   spend the token and become the account (admin only)
 *   POST /impersonate/stop             return to the administrator's own account
 */
class ImpersonationController extends Controller
{
    public function __construct(private ImpersonationService $impersonation) {}

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:255']]);

        return response()->json(['user' => $this->impersonation->start($request, $data['token'])]);
    }

    public function stop(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->impersonation->stop($request)]);
    }
}
