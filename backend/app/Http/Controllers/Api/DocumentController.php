<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the clinic prints and hands over, beside the prescription: the
 * statements an owner signs (GET /owners/{id}/statements), an animal's
 * clinical history (GET /patients/{id}/history) and the report of one
 * hospitalization (GET /hospitalizations/{id}/report).
 *
 * Both are reads and nothing else — a statement is paper the practice files,
 * and VetPal keeps no record of it (App\Services\DocumentService). Thin as
 * every controller here, and the service is injected per action rather than in
 * the constructor (safe under Octane; no stale per-request caches).
 */
class DocumentController extends Controller
{
    /**
     * The owner, their animals and the practice's letterhead — what all four
     * statements are headed with. The letterhead is the **clinic's** row, so a
     * colleague invited into a clinic prints the clinic's and not their own
     * blank one, exactly as a prescription does.
     */
    public function statements(Request $request, DocumentService $documents, string $id): JsonResponse
    {
        return response()->json($documents->consent($id, $request->user()->clinicRow()));
    }

    /** One animal's clinical history: what it is, and everything that was done to it. */
    public function history(Request $request, DocumentService $documents, string $id): JsonResponse
    {
        return response()->json($documents->history($id, $request->user()->clinicRow()));
    }

    /**
     * One hospitalization as a report: the stay, the animal, and the whole of
     * its monitoring sheet — the figures the browser draws the diagrams of.
     *
     * The three hospitalization tables still have no controller of their own
     * (App\Services\HospitalizationService): their CRUD, lists, cards and
     * filters are the generic Registry ones and the ward's board rides on the
     * dashboard. This is the **documents** feature's endpoint, exactly as an
     * animal's history is, and it lives here with its two siblings.
     */
    public function hospitalization(Request $request, DocumentService $documents, string $id): JsonResponse
    {
        return response()->json($documents->stay($id, $request->user()->clinicRow()));
    }
}
