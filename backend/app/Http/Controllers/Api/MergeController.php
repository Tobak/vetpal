<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MergeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Merging duplicate species or breeds (see App\Services\MergeService):
 *   GET  /merge/{table}/{id}?into=…   what it would do
 *   POST /merge/{table}/{id} {into}   merge, then the record merged into
 */
class MergeController extends Controller
{
    public function preview(Request $request, string $table, string $id, MergeService $merge): JsonResponse
    {
        return response()->json($merge->preview($table, $id, $this->into($request)));
    }

    public function merge(Request $request, string $table, string $id, MergeService $merge): JsonResponse
    {
        return response()->json($merge->merge($table, $id, $this->into($request)));
    }

    private function into(Request $request): string
    {
        return is_string($into = $request->input('into')) ? $into : '';
    }
}
