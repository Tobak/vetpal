<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\AccountRepository;
use App\Services\AccountService;
use App\Services\DeliveryService;
use App\Services\MessageService;
use App\Services\SettingService;
use App\Services\SmsGateway;
use App\Services\SmsService;
use App\Services\StorageService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The administration section's own two things (administrators only,
 * App\Http\Middleware\EnsureAdmin):
 *   GET   /admin/bootstrap        everything the panel needs once: the plans, the
 *                                 sizes and prices, the limits, the SMS packages,
 *                                 the site's switches and how many messages
 *                                 are unread
 *   PATCH /admin/maintenance  {on}  close the site to everyone but administrators
 *   PATCH /admin/single-session {on}  one login per account [285]: signing in
 *                                 anywhere puts the device signed in before out
 *   PATCH /admin/registration {on}  whether a new clinic may sign itself up
 *   PATCH /admin/delivery {channel, on?, to?}  whether emails and SMS go out, and
 *                                 to real addresses or the test one .env names [354]
 *   GET   /admin/sms-credits      what is left of our own account with the SMS
 *                                 provider, asked of it live; polled by the shell
 *
 * The accounts, the messages, the overview, the orders and the system picture
 * are controllers of their own (AdminAccountController and the rest): this one
 * would otherwise be the whole panel in one file, as it was.
 *
 * The constants are read **once** by the panel's shell and handed down to every
 * page of it, rather than ridden along on each list the way they used to be on
 * GET /admin/accounts: that list is now paged, and sending the price of a block
 * of space with every page of twenty accounts is the sort of thing that quietly
 * becomes the shape of a feature.
 */
class AdminController extends Controller
{
    public function bootstrap(MessageService $messages, SettingService $settings, DeliveryService $delivery): JsonResponse
    {
        return response()->json([
            'plans' => AccountService::PLANS,
            'plan_storage_gb' => StorageService::PLAN_GB,
            'plan_price_eur' => StorageService::PLAN_PRICE_EUR,
            'max_storage_gb' => AccountService::MAX_STORAGE_GB,
            'max_notes' => AccountService::MAX_NOTES,
            'block_gb' => StorageService::BLOCK_GB,
            'self_serve_blocks' => StorageService::SELF_SERVE_BLOCKS,
            'block_price_eur' => StorageService::BLOCK_PRICE_EUR,
            'max_paid_blocks' => AccountService::maxPaidBlocks(),
            'sms_packages' => SmsService::packages(),
            'max_sms' => SmsService::MAX_CREDITS,
            // How a page of accounts may be sorted, and how big one is.
            'sorts' => array_keys(AccountRepository::SORTS),
            'page_size' => 25,
            // What the messages pages are built from.
            'message_categories' => MessageService::CATEGORIES,
            'message_sources' => MessageService::SOURCES,
            // How long an ended clinic's records are kept before they may be deleted.
            'grace_days' => SubscriptionService::GRACE_DAYS,
            'maintenance' => $settings->maintenance(),
            'single_session' => $settings->singleSession(),
            'registration' => $settings->registration(),
            'delivery' => $delivery->state(),
            'unread' => $messages->unreadBySource(),
        ]);
    }

    /** Maintenance on or off; administrators are not shut out by it. */
    public function maintenance(Request $request, SettingService $settings): JsonResponse
    {
        $on = $settings->setMaintenance($request->boolean('on'));

        return response()->json([
            'maintenance' => $on,
            'message' => $on ? __('The site is now in maintenance.') : __('The site is open again.'),
        ]);
    }

    /**
     * One channel's two switches [354]: `on` (anything leaves at all) and `to`
     * (`real` or `test`), either or both. Answers with both channels as they
     * now stand, so the panel draws what is stored and not what it hoped.
     */
    public function delivery(Request $request, DeliveryService $delivery): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'in:'.implode(',', DeliveryService::CHANNELS)],
            'on' => ['sometimes', 'boolean'],
            'to' => ['sometimes', 'in:'.implode(',', DeliveryService::TARGETS)],
        ]);
        $delivery->set($data['channel'], $request->has('on') ? $request->boolean('on') : null, $data['to'] ?? null);

        return response()->json(['delivery' => $delivery->state()]);
    }

    /**
     * The provider's balance, asked of it on every call: not in the bootstrap,
     * because that is read once and this is the one figure on the panel that
     * moves by itself — every SMS any clinic sends takes from it. `configured`
     * tells «no provider» from «the provider did not answer» (credits null).
     */
    public function smsCredits(SmsGateway $sms): JsonResponse
    {
        return response()->json([
            'configured' => $sms->configured(),
            'credits' => $sms->credits(),
        ]);
    }

    /**
     * One login per account on or off [285]. Switching it **on** puts nobody
     * out by itself: it is read at the next request of each session, and a
     * session is only ever the wrong one once somebody has signed in somewhere
     * else since. Administrators are outside it, as they are outside
     * maintenance (App\Http\Middleware\EnsureSingleSession).
     */
    public function singleSession(Request $request, SettingService $settings): JsonResponse
    {
        $on = $settings->setSingleSession($request->boolean('on'));

        return response()->json([
            'single_session' => $on,
            'message' => $on
                ? __('One login per account: signing in anywhere ends the session before it.')
                : __('An account may now be signed in on several devices.'),
        ]);
    }

    /**
     * Public sign-up on or off. Off, POST /register is a 404 and the login page
     * offers no «Create an account»; accounts already made are untouched.
     */
    public function registration(Request $request, SettingService $settings): JsonResponse
    {
        $on = $settings->setRegistration($request->boolean('on'));

        return response()->json([
            'registration' => $on,
            'message' => $on ? __('Anyone can now create a clinic account.') : __('Sign-up is closed.'),
        ]);
    }
}
