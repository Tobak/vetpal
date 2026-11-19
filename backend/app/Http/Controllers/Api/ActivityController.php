<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The clinic's activity log [342] (App\Services\ActivityService):
 *
 *   GET  /activity?day=YYYY-MM-DD   that day's twenty newest acts (today when not a day), and `more`
 *   GET  /activity?day=…&before={id}  the next twenty of that day, older than that id [344]
 *   GET  /activity?after={id}       what has been done since — the open panel's poll
 *   GET  /activity/unseen           this reader's figure alone — the bar's live badge [343]
 *   POST /activity/seen {id}        this reader has seen as far as that
 *
 * Every answer carries this reader's `unseen` figure, so the panel can hand it
 * to the bar's badge without waiting for `/nav-counts`.
 *
 * Signed in and inside the clinic's group, not behind EnsureClinicOwner:
 * everybody in the practice reads it. Nothing takes a clinic or a person from
 * the request — both are the session's — and the log itself is written by
 * nothing here (App\Listeners\LogActivity).
 *
 * Thin, and the service is injected per action — safe under Octane.
 */
class ActivityController extends Controller
{
    public function index(Request $request, ActivityService $activity): JsonResponse
    {
        $user = $request->user();

        return response()->json($request->has('after')
            ? $activity->after($user, $request->query('after'))
            : $activity->day($user, $request->query('day'), $request->query('before')));
    }

    /**
     * The badge's own question [343]: what the others did that this reader
     * has not seen, asked every few seconds by every open tab while the panel
     * is shut — so it is the figure and nothing else, one indexed COUNT, and
     * `null` where the practice is one person (as `/nav-counts` says it).
     */
    public function unseen(Request $request, ActivityService $activity): JsonResponse
    {
        $user = $request->user();

        return response()->json(['unseen' => $activity->exists($user) ? $activity->unseen($user) : null]);
    }

    public function seen(Request $request, ActivityService $activity): JsonResponse
    {
        return response()->json(['unseen' => $activity->seen($request->user(), $request->input('id'))]);
    }
}
