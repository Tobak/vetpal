<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ActivityService;
use App\Services\AppointmentRequestService;
use App\Services\ChatService;
use App\Services\HospitalizationService;
use App\Services\NotifyService;
use App\Services\ProductOrderService;
use App\Services\SmsService;
use App\Services\StorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the navbar draws, in one answer:
 *
 *   GET /nav-counts   {appointment_requests: n, hospitalizations: n,
 *                      space: {used, limit, percent, warn, full}|null, sms: n|null,
 *                      chat: n|null, told: n|null, activity: n|null}
 *
 * All of it is asked **here** rather than each thing on an endpoint of its
 * own, because of who asks and how often: the navbar is on every page, so
 * this is read by every page the clinic has open, on a slow timer
 * (`core/nav-counts.ts`, `core/poll.ts`). One request costs one round trip; a
 * route per figure would cost one more for every figure ever added, on that
 * same timer, from every open tab.
 *
 * The first two are the **badges** on the menu's items. What earns one is a
 * list that can be **right** and longer than the reader last saw it: the
 * owners' asks, which somebody outside the clinic creates, and the ward,
 * which a colleague on another device admits to and discharges from.
 * Everything else is as long as this reader last made it.
 *
 * The other two are the **meters** in the bar — how full the clinic's file
 * space is, and how many SMS it has left — and they are the clinic owner's
 * alone (`null` for anybody else). Not for secrecy: a colleague may read both
 * of them elsewhere (GET /user/storage, GET /user/sms, and the dashboard's
 * own alert). It is that the meters are **the way to the form that buys
 * more**, and only the account holder has that form
 * (App\Http\Middleware\EnsureClinicOwner) — so for a colleague they would be
 * a door painted on a wall, and the figures are not worked out for a reader
 * who is not shown them.
 *
 * The last is the **unread messages** of the clinic's own conversation [327]
 * — this reader's own figure and not the practice's, since it is their own
 * reading that is being counted — and `null` by the same rule as the meters,
 * where there is nobody to talk to: a practice of one person would otherwise
 * be given a door to a room with nobody in it (App\Services\ChatService).
 *
 * `activity` is the activity log's unseen figure [342]: what the **others**
 * in the practice did since this reader last looked, one indexed COUNT over
 * (user_id, id) — and `null`, by the chat's own rule, where the practice is
 * one person and there is nobody else's act to count.
 *
 * `told` is the odd one: it is **drawn nowhere** [333]. It is how often this
 * practice has told an owner anything, and it is here because a clinic's
 * people share its records — one of them sends the day's reminders while
 * another has the calendar open, and that calendar goes on offering «Send»
 * for messages already gone. Nothing can be pushed to a browser here (no
 * broadcasting, and mod_php holds a worker for a held connection), so the
 * pages that show those buttons watch this number on the timer they already
 * keep and re-read **their own** payload when it moves — which is why the
 * figure itself need mean nothing, being only ever compared with the last one
 * that browser saw.
 *
 * Each badge is one indexed COUNT in its own feature's service — no joins, no
 * rows, no caps — which is what makes a timer worth it at all. Being so cheap
 * is the whole licence for this route, so anything added to it has to be that
 * cheap too: the SMS figure is a primary-key lookup on the clinic's own row,
 * the space is one `SUM(size)` over this clinic's `attachments` along its
 * `user_id` key — the same read the dashboard already makes on every load,
 * and made here only for the one reader who sees it — the chat is one
 * COUNT over (user_id, id), the index that table is built on, and `told` is a
 * column on the clinic's own row, which an owner already has in hand and a
 * colleague reaches by primary key (App\Models\User::clinicRow()).
 *
 * Thin, and the services are injected per action rather than in the
 * constructor — safe under Octane, no stale per-request state.
 */
class NavCountController extends Controller
{
    public function __invoke(
        Request $request,
        AppointmentRequestService $requests,
        HospitalizationService $ward,
        StorageService $storage,
        SmsService $sms,
        ChatService $chat,
        NotifyService $notify,
        ActivityService $activity,
        ProductOrderService $orders,
    ): JsonResponse {
        // The meters come off the clinic's own row, which for an owner is their
        // own; a colleague is handed nothing and nothing is asked for them.
        $user = $request->user();
        $owner = $user !== null && $user->isOwner() ? $user : null;

        return response()->json([
            'appointment_requests' => $requests->waiting(),
            // And the orders from the portal nobody has answered: one indexed COUNT too.
            'product_orders' => $orders->waiting(),
            'hospitalizations' => $ward->inWard(),
            'space' => $owner === null ? null : $storage->summary($owner),
            'sms' => $owner === null ? null : $sms->leftFor($owner),
            // And the conversation, which is everybody in the practice's — and
            // nobody's where the practice is one person.
            'chat' => $user === null || ! $chat->exists($user) ? null : $chat->unread($user),
            // And the one figure here that is drawn nowhere [333]: how often
            // this practice has told an owner anything. The pages that show a
            // «Send» button re-read themselves when it moves, so a message one
            // colleague sends stops being offered on everybody else's screen.
            'told' => $user === null ? null : $notify->told($user),
            // And what the others did that this reader has not seen [342].
            'activity' => $user === null || ! $activity->exists($user) ? null : $activity->unseen($user),
        ]);
    }
}
