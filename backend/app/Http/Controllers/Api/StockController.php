<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /stock/register?from=YYYY-MM-DD&to=YYYY-MM-DD — the controlled-drugs register (this month by default).
 * GET /stock/scan?code=… — what a scanned pack is, and the clinic's material and lot it matches.
 */
class StockController extends Controller
{
    public function scan(Request $request, StockService $stock): JsonResponse
    {
        $code = $request->query('code');
        $pack = is_string($code) ? $stock->scan($code) : null;

        return $pack === null
            ? response()->json(['message' => __('This is not a pack\'s barcode.')], 422)
            : response()->json($pack);
    }

    public function register(Request $request, StockService $stock): JsonResponse
    {
        [$from, $to] = [$request->query('from'), $request->query('to')];

        return response()->json($stock->register(is_string($from) ? $from : '', is_string($to) ? $to : ''));
    }
}
