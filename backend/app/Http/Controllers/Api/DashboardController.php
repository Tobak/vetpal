<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /dashboard?date=YYYY-MM-DD — record counts and the next scheduled appointments from that date (default today, from the current hour on). */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $dashboard): JsonResponse
    {
        $date = $request->query('date');

        return response()->json($dashboard->summary(is_string($date) ? $date : '', $request->user()));
    }
}
