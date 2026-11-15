<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /dashboard?date=YYYY-MM-DD&vet=V001 — what that day came to, the record
 * counts and the next scheduled appointments from it (default today, from the
 * current hour on). With a vet, the appointments and the reminders'
 * notifications are that doctor's only, and so is what the two «tell everyone»
 * buttons would send; the day's own figures stay the clinic's.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $dashboard): JsonResponse
    {
        $date = $request->query('date');
        $vet = $request->query('vet');

        // The clinic's row, not the signed-in one: a colleague invited into it
        // carries none of the space or SMS the summary reports on.
        return response()->json($dashboard->summary(is_string($date) ? $date : '', $request->user()?->clinicRow(), is_string($vet) ? $vet : null));
    }
}
