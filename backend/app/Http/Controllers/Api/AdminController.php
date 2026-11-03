<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountService;
use App\Services\ImpersonationService;
use App\Services\MessageService;
use App\Services\SettingService;
use App\Services\SmsService;
use App\Services\StorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The administration pages (administrators only, App\Http\Middleware\EnsureAdmin):
 *   GET   /admin/accounts                                     every account, its plan, size and file space
 *   PATCH /admin/accounts/{id}        {plan?, storage_limit?, paid_blocks?, notes?, active?, add_sms?}  change its plan, its space (GB, null = the plan's), the space it is charged for (blocks) or the note kept about it, give it SMS (or take some back), deactivate / activate it
 *   GET   /admin/accounts/{id}/log                            what was done to its plan, its space and its SMS, newest first
 *   GET   /admin/accounts/{id}/bills                          what each of its months comes to, newest first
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
        return response()->json(['data' => $this->accounts->all(), 'plans' => AccountService::PLANS,
            'plan_storage_gb' => StorageService::PLAN_GB, 'max_storage_gb' => AccountService::MAX_STORAGE_GB,
            'max_notes' => AccountService::MAX_NOTES,
            'block_gb' => StorageService::BLOCK_GB, 'self_serve_blocks' => StorageService::SELF_SERVE_BLOCKS,
            'block_price_eur' => StorageService::BLOCK_PRICE_EUR, 'max_paid_blocks' => AccountService::maxPaidBlocks(),
            'sms_packages' => SmsService::packages(), 'max_sms' => SmsService::MAX_CREDITS]);
    }

    public function updateAccount(Request $request, int $id): JsonResponse
    {
        return response()->json(['message' => __('Account updated.'),
            'data' => $this->accounts->update($request->user(), $id, $request->only(['plan', 'ends_at', 'storage_limit', 'paid_blocks', 'notes', 'active', 'add_sms']))]);
    }

    /** What ($id)'s months come to, `next` included: the same figures the clinic sees in its own settings. */
    public function accountBills(int $id): JsonResponse
    {
        return response()->json([
            'data' => $this->accounts->bills($id),
            'next' => $this->accounts->nextBill($id),
        ]);
    }

    /** What was done to ($id)'s plan, space and SMS, newest first: the log shown in the account's row. */
    public function accountLog(int $id): JsonResponse
    {
        return response()->json(['data' => $this->accounts->log($id)]);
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
