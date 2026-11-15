<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PrescriptionService;
use App\Services\RecordService;
use App\Support\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /prescriptions and PUT /prescriptions/{id} — a prescription with the
 * medicines on it ({...fields, items: [...]}), saved together; and
 * GET /prescriptions/{id}/document, everything the printed sheet says.
 *
 * The same shape as App\Http\Controllers\Api\VisitController, for the same
 * reason: a document and its lines are one thing to save, and a refused line
 * must leave nothing behind. Services are injected per action, not in the
 * constructor (safe under Octane; no stale per-request caches).
 */
class PrescriptionController extends Controller
{
    private const TABLE = 'prescriptions';

    public function store(Request $request, PrescriptionService $prescriptions, RecordService $records): JsonResponse
    {
        $saved = $prescriptions->save(null, $request->except('items'), $request->input('items'));

        return response()->json(['message' => __(':kind created.', ['kind' => Registry::kind(self::TABLE)]),
            'data' => $saved['data'], 'warnings' => $records->warnings(self::TABLE, $saved['data'])], 201);
    }

    public function update(Request $request, PrescriptionService $prescriptions, RecordService $records, string $id): JsonResponse
    {
        $saved = $prescriptions->save($id, $request->except('items'), $request->input('items'));

        return response()->json(['message' => __(':kind updated.', ['kind' => Registry::kind(self::TABLE)]),
            'data' => $saved['data'], 'warnings' => $records->warnings(self::TABLE, $saved['data'])]);
    }

    /**
     * What the sheet is printed from. The practice's letterhead is the
     * **clinic's** row, so a colleague invited into a clinic prints the
     * clinic's and not their own blank one.
     */
    public function document(Request $request, PrescriptionService $prescriptions, string $id): JsonResponse
    {
        return response()->json($prescriptions->document($id, $request->user()->clinicRow()));
    }
}
