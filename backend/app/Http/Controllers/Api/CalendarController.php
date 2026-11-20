<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CalendarService;
use App\Services\NotifyService;
use App\Services\RecordService;
use App\Services\VetInviteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /calendar?week=YYYY-MM-DD&vet=V001&room=W001 — appointments of the week
 * (Monday–Sunday) containing the date, optionally one vet's or one room's.
 * GET /calendar/ward?week=YYYY-MM-DD — the same week of the same page's other
 * tab: who was in the clinic on each of its days. Neither the vet nor the
 * room narrows that one (App\Services\CalendarService::ward).
 * Layout is done by the Angular calendar.
 * PATCH /calendar/appointments/{id} {start_time, end_time?} — move or resize one
 * (drag and drop); the answer carries 'warnings' when it has landed in a room
 * that is already taken at that hour, and 'notify' — what may be sent about it
 * now that it is there.
 * PATCH /calendar/stays/{id} {admitted_at?|expected_discharge?} — the ward's
 * own drag [248][249]: a stay still on, pulled by the day it came in or by the
 * day it is expected out. The answer carries 'warnings' as the move above
 * does, the cage it is in being the thing worth a word here.
 */
class CalendarController extends Controller
{
    public function __invoke(Request $request, CalendarService $calendar): JsonResponse
    {
        $week = $request->query('week');
        $vet = $request->query('vet');
        $room = $request->query('room');

        return response()->json($calendar->week(is_string($week) ? $week : '', is_string($vet) ? $vet : null,
            is_string($room) ? $room : null));
    }

    public function ward(Request $request, CalendarService $calendar): JsonResponse
    {
        $week = $request->query('week');

        return response()->json($calendar->ward(is_string($week) ? $week : ''));
    }

    public function move(Request $request, CalendarService $calendar, RecordService $records,
        NotifyService $notify, VetInviteService $invites, string $id): JsonResponse
    {
        [$start, $end] = [$request->input('start_time'), $request->input('end_time')];
        $data = $calendar->move($id, is_string($start) ? $start : '', is_string($end) ? $end : null);

        $message = is_string($end)
            ? __('Appointment set to :from–:to.', ['from' => substr($data['start_time'], 0, 16), 'to' => substr((string) $data['end_time'], 11, 5)])
            : __('Appointment moved to :time.', ['time' => substr($data['start_time'], 0, 16)]);

        // Read after the move, of the time it has landed at: whether the owner can
        // be told about it now, and whether they still have been (a retime drops
        // the stamps — App\Listeners\ForgetNotified). It is the same answer a
        // record's own buttons are drawn from (GET /notify/state), so a card's
        // notify buttons come alive — or go grey — the moment it lands, without
        // the week being read over again. Null where nothing is sent about it.
        return response()->json(['message' => $message, 'data' => $data,
            'warnings' => $records->warnings('appointments', $data),
            'notify' => $notify->state('appointments', $id),
            // And the vet's invitation the same way [429]: whether it may be sent
            // at the hour it has landed at, so the card's calendar icon is right
            // the moment it lands too.
            'vet_invite' => $invites->state($id)]);
    }

    /**
     * The ward week's drag: one end of a stay to another day. Nothing is sent
     * to anybody about a stay, so there is no 'notify' here — only what the
     * save is worth saying about it, which is the cage it shares.
     */
    public function moveStay(Request $request, CalendarService $calendar, RecordService $records, string $id): JsonResponse
    {
        [$in, $out] = [$request->input('admitted_at'), $request->input('expected_discharge')];
        $data = $calendar->moveStay($id, is_string($in) ? $in : null, is_string($out) ? $out : null);

        $message = is_string($out)
            ? __('Expected out on :day.', ['day' => substr((string) $data['expected_discharge'], 0, 10)])
            : __('Admission set to :time.', ['time' => substr((string) $data['admitted_at'], 0, 16)]);

        return response()->json(['message' => $message, 'data' => $data,
            'warnings' => $records->warnings('hospitalizations', $data)]);
    }
}
