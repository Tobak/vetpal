<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Controller;
use App\Services\ForumService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The forum every account of the site shares [334] (App\Services\ForumService):
 *
 *   GET    /forum                      the boards, with how many posts each holds
 *   GET    /forum/boards/{board}       a page of a board  ?page=
 *   POST   /forum/boards/{board}       {title, body}   write a post
 *   GET    /forum/posts/{id}           a post and its replies
 *   POST   /forum/posts/{id}/replies   {body}          answer it
 *   DELETE /forum/posts/{id}           its author, or an administrator
 *   DELETE /forum/replies/{id}         the same
 *   POST   /forum/posts/{id}/vote      vote for an idea  ·  /vote/off  take it back
 *
 * **The language is the request's own** [335] — `app()->getLocale()`, which
 * App\Http\Middleware\SetLocale set from the `X-Locale` every request of the
 * app carries — so the boards and their lists are the page's language, and a
 * post is written in it, with nothing in the body to say otherwise.
 *
 * Signed in, and that is the whole of the door: whoever is using the site is
 * who is writing, with no second account to make. Nothing takes an author or
 * a practice from the request — both are the session's — and nothing here
 * reads the Tenant, the forum being the one part of a clinic's app that is
 * not the clinic's.
 *
 * **Nobody writes while an administrator is looking at an account from the
 * panel** (`impersonator_id` in the session): the signed-in row is then the
 * clinic's, and a post would go out to every other practice under a name
 * whose owner never typed it. Reading is as it would be for the clinic.
 *
 * Thin, and the service is injected per action rather than in the
 * constructor — safe under Octane, no stale per-request state.
 */
class ForumController extends Controller
{
    public function index(ForumService $forum): JsonResponse
    {
        return response()->json(['boards' => $forum->boards(app()->getLocale())]);
    }

    public function board(string $board, Request $request, ForumService $forum): JsonResponse
    {
        return response()->json($forum->board($request->user(), $board, app()->getLocale(), $request->query('page')));
    }

    public function store(string $board, Request $request, ForumService $forum): JsonResponse
    {
        $this->asThemselves($request);

        return response()->json([
            'post' => $forum->write($request->user(), $board, app()->getLocale(), $request->input('title'), $request->input('body')),
        ], 201);
    }

    public function show(string $id, Request $request, ForumService $forum): JsonResponse
    {
        return response()->json($forum->post($request->user(), $id));
    }

    public function reply(string $id, Request $request, ForumService $forum): JsonResponse
    {
        $this->asThemselves($request);

        return response()->json($forum->reply($request->user(), $id, $request->input('body')), 201);
    }

    public function destroy(string $id, Request $request, ForumService $forum): JsonResponse
    {
        $this->asThemselves($request);
        $forum->deletePost($request->user(), $id);

        // Nothing to say that the browser does not already know: the page it
        // goes back to is the board, which is read again.
        return response()->json(['deleted' => true]);
    }

    public function destroyReply(string $id, Request $request, ForumService $forum): JsonResponse
    {
        $this->asThemselves($request);

        return response()->json($forum->deleteReply($request->user(), $id));
    }

    /**
     * Two addresses and not one toggle, as the chat's like has [332]: which
     * way the press goes is the browser's to say, so two presses of a slow
     * button are one vote and never a vote taken back.
     */
    public function vote(string $id, Request $request, ForumService $forum): JsonResponse
    {
        $this->asThemselves($request);

        return response()->json(['post' => $forum->setVote($request->user(), $id, true)]);
    }

    public function unvote(string $id, Request $request, ForumService $forum): JsonResponse
    {
        $this->asThemselves($request);

        return response()->json(['post' => $forum->setVote($request->user(), $id, false)]);
    }

    /**
     * Refuse a write made from inside somebody else's account.
     *
     * @throws RecordException 403
     */
    private function asThemselves(Request $request): void
    {
        if ($request->hasSession() && $request->session()->has('impersonator_id')) {
            throw new RecordException([__('You are viewing this account: nothing is written to the forum in its name.')], 403);
        }
    }
}
