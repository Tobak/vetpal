<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountService;
use App\Services\ImpersonationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The accounts an administrator looks after (administrators only,
 * App\Http\Middleware\EnsureAdmin):
 *   GET    /admin/accounts?q&plan&status&sort&dir&offset&limit   a page of them, with how many there are in all
 *   GET    /admin/accounts/{id}                                 one of them, as the account's own page reads it
 *   PATCH  /admin/accounts/{id}  {plan?, ends_at?, storage_limit?, paid_blocks?, notes?, active?, add_sms?}
 *   GET    /admin/accounts/{id}/log                             what was done to its plan, its space and its SMS, newest first
 *   GET    /admin/accounts/{id}/bills                           what each of its months comes to, and the next one
 *   POST   /admin/accounts/{id}/impersonate                     a one-time token to open that account (log in as it)
 *
 * The list is read a page at a time (App\Repositories\AccountRepository): each
 * row carries eight correlated subqueries, so reading every account to draw
 * twenty of them was eight queries' work per account nobody was looking at.
 */
class AdminAccountController extends Controller
{
    /** A page of accounts, narrowed by the panel's search box and its filters. */
    public function index(Request $request, AccountService $accounts): JsonResponse
    {
        return response()->json($accounts->page($request->only(['q', 'plan', 'status', 'sort', 'dir', 'offset', 'limit'])));
    }

    /** One account, for its own page. */
    public function show(int $id, AccountService $accounts): JsonResponse
    {
        return response()->json(['data' => $accounts->one($id)]);
    }

    public function update(Request $request, int $id, AccountService $accounts): JsonResponse
    {
        return response()->json(['message' => __('Account updated.'),
            'data' => $accounts->update($request->user(), $id, $request->only(['plan', 'ends_at', 'storage_limit', 'paid_blocks', 'notes', 'active', 'add_sms']))]);
    }

    /** What was done to ($id)'s plan, space and SMS, newest first. */
    public function log(int $id, AccountService $accounts): JsonResponse
    {
        return response()->json(['data' => $accounts->log($id)]);
    }

    /** What ($id)'s months come to, `next` included: the same figures the clinic sees in its own settings. */
    public function bills(int $id, AccountService $accounts): JsonResponse
    {
        return response()->json([
            'data' => $accounts->bills($id),
            'next' => $accounts->nextBill($id),
        ]);
    }

    /** A one-time, short-lived token to open ($id)'s account; spent at once by POST /impersonate/start. */
    public function impersonate(Request $request, int $id, ImpersonationService $impersonation): JsonResponse
    {
        return response()->json(['token' => $impersonation->mint($request->user(), $id)]);
    }
}
