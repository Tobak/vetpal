<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /search?q=Λού — the clinic's records matching what was typed, a few of
 * each table, for the box at the top of the page. Nothing is translated here:
 * the answer names the table and the app writes the word for it out of the
 * dictionaries it already has. Where `q` is a pack's barcode, `pack` is what
 * it says (StockService::scan), for the box to offer what the clinic lacks.
 */
class SearchController extends Controller
{
    public function __invoke(Request $request, SearchService $search): JsonResponse
    {
        $q = $request->query('q');

        return response()->json($search->results(is_string($q) ? $q : ''));
    }
}
