<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CalendarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /calendar?week=YYYY-MM-DD&vet=V001 — appointments of the week
 * (Monday–Sunday) containing the date. Layout is done by the Angular calendar.
 * PATCH /calendar/appointments/{id} {start_time, end_time?} — move or resize one (drag and drop).
 */
class CalendarController extends Controller
{
    public function __invoke(Request $request, CalendarService $calendar): JsonResponse
    {
        $week = $request->query('week');
        $vet = $request->query('vet');

        return response()->json($calendar->week(is_string($week) ? $week : '', is_string($vet) ? $vet : null));
    }

    public function move(Request $request, CalendarService $calendar, string $id): JsonResponse
    {
        [$start, $end] = [$request->input('start_time'), $request->input('end_time')];
        $data = $calendar->move($id, is_string($start) ? $start : '', is_string($end) ? $end : null);

        $message = is_string($end)
            ? __('Appointment set to :from–:to.', ['from' => substr($data['start_time'], 0, 16), 'to' => substr((string) $data['end_time'], 11, 5)])
            : __('Appointment moved to :time.', ['time' => substr($data['start_time'], 0, 16)]);

        return response()->json(['message' => $message, 'data' => $data]);
    }
}
