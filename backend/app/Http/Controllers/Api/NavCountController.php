<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppointmentRequestService;
use App\Services\HospitalizationService;
use App\Services\SmsService;
use App\Services\StorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the navbar draws, in one answer:
 *
 *   GET /nav-counts   {appointment_requests: n, hospitalizations: n,
 *                      space: {used, limit, percent, warn, full}|null, sms: n|null}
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
 * Each badge is one indexed COUNT in its own feature's service — no joins, no
 * rows, no caps — which is what makes a timer worth it at all. Being so cheap
 * is the whole licence for this route, so anything added to it has to be that
 * cheap too: the SMS figure is a primary-key lookup on the clinic's own row,
 * and the space is one `SUM(size)` over this clinic's `attachments` along its
 * `user_id` key — the same read the dashboard already makes on every load,
 * and made here only for the one reader who sees it.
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
    ): JsonResponse {
        // The meters come off the clinic's own row, which for an owner is their
        // own; a colleague is handed nothing and nothing is asked for them.
        $user = $request->user();
        $owner = $user !== null && $user->isOwner() ? $user : null;

        return response()->json([
            'appointment_requests' => $requests->waiting(),
            'hospitalizations' => $ward->inWard(),
            'space' => $owner === null ? null : $storage->summary($owner),
            'sms' => $owner === null ? null : $sms->leftFor($owner),
        ]);
    }
}
