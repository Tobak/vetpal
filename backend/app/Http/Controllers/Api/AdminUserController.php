<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdminUserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /admin/users — every login, a page at a time, searched by the panel's
 * box. Opening one is POST /admin/accounts/{id}/impersonate, which takes any
 * login and not only an account holder.
 */
class AdminUserController extends Controller
{
    public function index(Request $request, AdminUserService $users): JsonResponse
    {
        return response()->json($users->page($request->only(['q', 'offset', 'limit'])));
    }
}
