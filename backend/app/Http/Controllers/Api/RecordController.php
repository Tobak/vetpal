<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NotifyService;
use App\Services\RecordService;
use App\Services\VetInviteService;
use App\Support\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD for every table in App\Support\Registry under /api/records/{table}
 * (the route only matches Registry table names). Problems are thrown by the
 * service as RecordException and rendered as JSON (422 / 404 / 409); a save
 * that went through but is worth a word carries 'warnings' (a room booked
 * twice over — see RecordService::warnings).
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
    public function show(Request $request, RecordService $records, string $table, string $id): JsonResponse
    {
        // ?children=1: with the counts the card's folding headlines are written
        // from (App\Services\RecordService::cardCounts). Off by default — the
        // same route is the background «confirmed yet?» question, which wants
        // the row alone.
        return response()->json($records->show($table, $id, $request->boolean('children')));
    }

    /** POST /records/{table} — the ID is generated. */
    public function store(Request $request, RecordService $records, string $table): JsonResponse
    {
        $created = $records->create($table, $request->all());

        return response()->json(['message' => __(':kind created.', ['kind' => Registry::kind($table)]),
            'data' => $created['data'], 'warnings' => $records->warnings($table, $created['data'])], 201);
    }

    /** PUT /records/{table}/{id} — the ID itself can't change. */
    public function update(Request $request, RecordService $records, string $table, string $id): JsonResponse
    {
        $data = $records->update($table, $id, $request->all());

        return response()->json(['message' => __(':kind updated.', ['kind' => Registry::kind($table)]),
            'data' => $data, 'warnings' => $records->warnings($table, $data)]);
    }

    /** GET /records/{table}/{id}/delete-preview — what deleting it would also delete (for the confirmation). */
    public function deletePreview(RecordService $records, string $table, string $id): JsonResponse
    {
        return response()->json($records->deletePreview($table, $id));
    }

    /**
     * DELETE /records/{table}/{id}?notify=sms,email — refused (409) while other
     * records refer to it. `notify` also tells the owner that it is off, where
     * the question was allowed to offer that (an appointment they have already
     * been told about): the row is read while it is still there, and the
     * message goes only once the delete has gone through — so nobody is ever
     * told about a delete that was refused.
     *
     * `vet=1` does the same for an appointment's vet [421]: the calendar
     * invitation they were sent is withdrawn once the appointment is gone.
     */
    public function destroy(Request $request, RecordService $records, NotifyService $notify, VetInviteService $invites,
        string $table, string $id): JsonResponse
    {
        $channels = $request->query('notify');
        $row = $channels ? $notify->before($table, $id) : null;
        $invited = $table === 'appointments' && $request->query('vet') === '1' ? $invites->before($id) : null;
        $records->delete($table, $id);
        $told = $notify->calledOff($request->user()->clinicRow(), $row, $channels);
        $vetTold = $invites->deleted($request->user()->clinicRow(), $invited);
        $said = [__(':kind deleted.', ['kind' => Registry::kind($table)])];
        if ($vetTold === true) {
            $said[] = __('The cancellation was sent to :email.', ['email' => trim((string) ($invited->vet_invited_to ?? $invited->vet_email ?? ''))]);
        } elseif ($vetTold === false) {
            $said[] = __('The email could not be sent. Please try again.');
        }
        if (in_array('sms', $told['sent'], true)) {
            $said[] = __('SMS sent. :left left.', ['left' => $told['sms_left']]);
        }
        if (in_array('email', $told['sent'], true)) {
            $said[] = __('Email sent.');
        }
        if ($told['unpaid']) {
            $said[] = __('No SMS left to send. Order a package in your settings.');
        }
        if (in_array('sms', $told['failed'], true)) {
            $said[] = __('The SMS could not be sent. Please try again.');
        }
        if (in_array('email', $told['failed'], true)) {
            $said[] = __('The email could not be sent. Please try again.');
        }

        return response()->json(['message' => implode(' ', $said), ...$told]);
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
