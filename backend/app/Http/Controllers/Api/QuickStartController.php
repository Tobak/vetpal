<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\QuickStartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The quick start on a new clinic's dashboard (see App\Services\QuickStartService),
 * the account holder's:
 *
 *   GET  /quick-start          {steps: {vets: bool, …}, kits: {materials: n, services: n, breeds: n}}
 *   POST /quick-start/{kit}    add a list in the page's language → {added: n}
 *   POST /quick-start/hide     put the card away
 *   POST /quick-start/show     bring it back
 *
 * The language is the request's own (X-Locale), so the page's flag decides
 * what the lists are named in.
 */
class QuickStartController extends Controller
{
    public function state(Request $request, QuickStartService $quickStart): JsonResponse
    {
        return response()->json($quickStart->state(app()->getLocale(), (int) $request->user()->id));
    }

    public function add(QuickStartService $quickStart, string $kit): JsonResponse
    {
        return response()->json(['added' => $quickStart->add($kit, app()->getLocale())]);
    }

    public function hide(Request $request, QuickStartService $quickStart): JsonResponse
    {
        $quickStart->hide((int) $request->user()->id, true);

        return response()->json(['quick_start' => false]);
    }

    public function show(Request $request, QuickStartService $quickStart): JsonResponse
    {
        $quickStart->hide((int) $request->user()->id, false);

        return response()->json(['quick_start' => true]);
    }
}
