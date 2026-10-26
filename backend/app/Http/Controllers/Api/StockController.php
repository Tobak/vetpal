<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /stock/register?from=YYYY-MM-DD&to=YYYY-MM-DD — the controlled-drugs register (this month by default). */
class StockController extends Controller
{
    public function register(Request $request, StockService $stock): JsonResponse
    {
        [$from, $to] = [$request->query('from'), $request->query('to')];

        return response()->json($stock->register(is_string($from) ? $from : '', is_string($to) ? $to : ''));
    }
}
