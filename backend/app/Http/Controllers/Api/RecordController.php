<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD for every table in App\Support\Registry under /api/records/{table}
 * (the route only matches Registry table names). Problems are thrown by the
 * service as RecordException and rendered as JSON (422 / 404 / 409).
 *
 * RecordService is injected per action, not in the constructor: Laravel keeps
 * controller instances alive, and the service's per-request label cache must
 * not outlive its request (long-running workers, Octane).
 */
class RecordController extends Controller
{
    /** GET /records/{table}?q=&sort=&dir=&offset=&limit=&{fk}= */
    public function index(Request $request, RecordService $records, string $table): JsonResponse
    {
        $opt = $records->listOptions($table, $request->query());
        $page = $records->list($table, $opt, (int) $request->query('offset', 0), (int) $request->query('limit', RecordService::PAGE_SIZE));

        return response()->json($page + ['options' => $opt]);
    }

    /** GET /records/{table}/{id} */
    public function show(RecordService $records, string $table, string $id): JsonResponse
    {
        return response()->json($records->show($table, $id));
    }

    /** POST /records/{table} — the ID is generated. */
    public function store(Request $request, RecordService $records, string $table): JsonResponse
    {
        $created = $records->create($table, $request->all());

        return response()->json(['message' => __('Record :id created.', ['id' => $created['id']]), 'data' => $created['data']], 201);
    }

    /** PUT /records/{table}/{id} — the ID itself can't change. */
    public function update(Request $request, RecordService $records, string $table, string $id): JsonResponse
    {
        return response()->json(['message' => __('Record updated.'), 'data' => $records->update($table, $id, $request->all())]);
    }

    /** DELETE /records/{table}/{id} — refused (409) while other records refer to it. */
    /** GET /records/{table}/{id}/delete-preview — what deleting it would also delete (for the confirmation). */
    public function deletePreview(RecordService $records, string $table, string $id): JsonResponse
    {
        return response()->json($records->deletePreview($table, $id));
    }

    public function destroy(RecordService $records, string $table, string $id): JsonResponse
    {
        $records->delete($table, $id);

        return response()->json(['message' => __('Record deleted.')]);
    }

    /** GET /records/{table}/options — dropdown choices for fields that link to this table. */
    public function options(RecordService $records, string $table): JsonResponse
    {
        return response()->json(['data' => $records->options($table)]);
    }

    /** GET /records/{table}/next-id — the ID a new record will get (shown in the form). */
    public function nextId(RecordService $records, string $table): JsonResponse
    {
        return response()->json(['id' => $records->nextId($table)]);
    }
}
