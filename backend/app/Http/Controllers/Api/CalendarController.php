<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CalendarService;
use App\Services\NotifyService;
use App\Services\RecordService;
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
        NotifyService $notify, string $id): JsonResponse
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
            'notify' => $notify->state('appointments', $id)]);
    }
}
