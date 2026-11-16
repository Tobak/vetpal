<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppointmentRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The clinic's side of an appointment request
 * (App\Services\AppointmentRequestService):
 *
 *   GET  /appointment-requests/pending        what it has not answered yet
 *   GET  /appointment-requests/waiting        how many, for the navbar's badge
 *   GET  /appointment-requests/for/{id}       how one appointment stands with them
 *   POST /appointment-requests/{id}/booked    the appointment it became
 *   POST /appointment-requests/{id}/declined  no
 *
 * Reading and editing a request as a record is the generic API's work like
 * any other Registry table; what is here is the two answers, which change a
 * row's state and must be exactly-once however many people press at once.
 *
 * Thin, and the service is injected per action rather than in the
 * constructor — safe under Octane, no stale per-request state.
 */
class AppointmentRequestController extends Controller
{
    /** The queue, soonest day first: what the dashboard draws. */
    public function pending(AppointmentRequestService $requests): JsonResponse
    {
        return response()->json($requests->queue());
    }

    /**
     * Just the number, for the badge on the navbar's own menu item. A route of
     * its own and not `pending` above, because this one is asked by every page
     * the clinic has open on a slow timer and must stay a single indexed
     * COUNT — the rows, their joins to the pet and the owner, and the cap are
     * all a page's business and none of a badge's.
     */
    public function waiting(AppointmentRequestService $requests): JsonResponse
    {
        return response()->json(['count' => $requests->waiting()]);
    }

    /**
     * How one appointment stands with the owners' asks: the one it answered,
     * and the ones for its animal still waiting that it could answer.
     *
     * Read in the background by an appointment's own card. `data` is null
     * where there is nothing to say, which is most appointments — the card
     * then draws no such part at all, exactly as «Tell the owner» does.
     */
    public function state(AppointmentRequestService $requests, string $appointment): JsonResponse
    {
        return response()->json(['data' => $requests->stateFor($appointment)]);
    }

    /** Booked, as this appointment. */
    public function booked(Request $request, AppointmentRequestService $requests, string $id): JsonResponse
    {
        $appointment = $request->input('appointment_id');

        return response()->json([
            'message' => __('The request has been booked.'),
            'data' => $requests->answer($id, 'booked', is_scalar($appointment) ? (string) $appointment : null),
        ]);
    }

    /**
     * Declined. No message is written to the owner — the clinic answers in
     * its own way — but a device of theirs is told, if they have asked to be
     * (App\Services\PortalPushService): a decline is the one answer nothing
     * else would ever say, a booking being told by the appointment itself.
     */
    public function declined(AppointmentRequestService $requests, string $id): JsonResponse
    {
        return response()->json([
            'message' => __('The request has been declined.'),
            'data' => $requests->answer($id, 'declined'),
        ]);
    }
}
