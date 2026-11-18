<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppointmentRequestService;
use App\Services\HospitalizationService;
use Illuminate\Http\JsonResponse;

/**
 * The numbers on the navbar's menu items, in one answer:
 *
 *   GET /nav-counts   {appointment_requests: n, hospitalizations: n}
 *
 * Two tables carry a badge and both are asked **here** rather than each on an
 * endpoint of its own, because of who asks and how often: the menu is on
 * every page, so this is read by every page the clinic has open, on a slow
 * timer (`core/nav-counts.ts`, `core/poll.ts`). One request for both numbers
 * costs one round trip; a route per badge would cost one more for every badge
 * ever added, on that same timer, from every open tab.
 *
 * What a badge is for is a list that can be **right** and longer than the
 * reader last saw it: the owners' asks, which somebody outside the clinic
 * creates, and the ward, which a colleague on another device admits to and
 * discharges from. Everything else is as long as this reader last made it.
 *
 * Each number is one indexed COUNT in its own feature's service — no joins,
 * no rows, no caps — which is what makes a timer worth it at all. Being so
 * cheap is the whole licence for this route, so anything added to it has to
 * be that cheap too.
 *
 * Thin, and the services are injected per action rather than in the
 * constructor — safe under Octane, no stale per-request state.
 */
class NavCountController extends Controller
{
    public function __invoke(AppointmentRequestService $requests, HospitalizationService $ward): JsonResponse
    {
        return response()->json([
            'appointment_requests' => $requests->waiting(),
            'hospitalizations' => $ward->inWard(),
        ]);
    }
}
