<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\VisitService;
use App\Support\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /visits and PUT /visits/{id} — a clinical history entry with the
 * materials used in it ({...fields, materials: [...]}), saved together.
 */
class VisitController extends Controller
{
    /** A visit is a clinical history entry, and that is what a message about it says it is. */
    private const TABLE = 'clinical_history';

    public function store(Request $request, VisitService $visits): JsonResponse
    {
        $saved = $visits->save(null, $request->except('materials'), $request->input('materials'));

        return response()->json(['message' => __(':kind :id created.', ['kind' => Registry::kind(self::TABLE), 'id' => $saved['id']]),
            'data' => $saved['data']], 201);
    }

    public function update(Request $request, VisitService $visits, string $id): JsonResponse
    {
        $saved = $visits->save($id, $request->except('materials'), $request->input('materials'));

        return response()->json(['message' => __(':kind :id updated.', ['kind' => Registry::kind(self::TABLE), 'id' => $id]),
            'data' => $saved['data']]);
    }
}
