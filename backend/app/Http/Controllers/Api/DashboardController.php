<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /dashboard?date=YYYY-MM-DD&vet=V001 — record counts and the next
 * scheduled appointments from that date (default today, from the current hour
 * on). With a vet, the appointments and the reminders' notifications are that
 * doctor's only, and so is what the two «tell everyone» buttons would send.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $dashboard): JsonResponse
    {
        $date = $request->query('date');
        $vet = $request->query('vet');

        return response()->json($dashboard->summary(is_string($date) ? $date : '', $request->user(), is_string($vet) ? $vet : null));
    }
}
