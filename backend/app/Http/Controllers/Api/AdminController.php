<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountService;
use App\Services\ImpersonationService;
use App\Services\MessageService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The administration pages (administrators only, App\Http\Middleware\EnsureAdmin):
 *   GET   /admin/accounts                                     every account, its plan and size
 *   PATCH /admin/accounts/{id}        {plan?, active?}        change its plan, deactivate / activate it
 *   POST  /admin/accounts/{id}/impersonate                    a one-time token to open that account (log in as it)
 *   GET   /admin/messages?source=app|landing&status=          messages, newest first, with counts per status
 *   PATCH /admin/messages/{id}        {status?, reply?}       mark unread / read / answered; an answer marks it answered
 *   PATCH /admin/maintenance          {on}                    close the site to everyone but administrators
 */
class AdminController extends Controller
{
    public function __construct(
        private AccountService $accounts,
        private MessageService $messages,
        private ImpersonationService $impersonation,
        private SettingService $settings,
    ) {}

    public function accounts(): JsonResponse
    {
        return response()->json(['data' => $this->accounts->all(), 'plans' => AccountService::PLANS]);
    }

    public function updateAccount(Request $request, int $id): JsonResponse
    {
        return response()->json(['message' => __('Account updated.'),
            'data' => $this->accounts->update($request->user(), $id, $request->only(['plan', 'active']))]);
    }

    /** A one-time, short-lived token to open ($id)'s account; spent at once by POST /impersonate/start. */
    public function impersonate(Request $request, int $id): JsonResponse
    {
        return response()->json(['token' => $this->impersonation->mint($request->user(), $id)]);
    }

    public function messages(Request $request): JsonResponse
    {
        $source = $request->query('source', 'app');
        $status = $request->query('status');

        return response()->json($this->messages->list(is_string($source) ? $source : '', is_string($status) && $status !== '' ? $status : null));
    }

    /** Maintenance on or off; administrators are not shut out by it. */
    public function maintenance(Request $request): JsonResponse
    {
        $on = $this->settings->setMaintenance($request->boolean('on'));

        return response()->json([
            'maintenance' => $on,
            'message' => $on ? __('The site is now in maintenance.') : __('The site is open again.'),
        ]);
    }

    public function updateMessage(Request $request, int $id): JsonResponse
    {
        $text = fn (string $key) => is_string($v = $request->input($key)) ? $v : null;

        return response()->json(['data' => $this->messages->update($id, $text('status'), $text('reply'))]);
    }
}
