<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The clinic's own conversation (App\Services\ChatService):
 *
 *   GET  /chat                 the newest messages, and this reader's unread figure
 *   GET  /chat?after={id}      what is newer than that — the dock's poll
 *   GET  /chat?before={id}     one page further back — the «older» button
 *   GET  /chat?likes_from={id} …with the likes of everything from that message up
 *   POST /chat    {body, reply_to?}   say something, answering a message or not
 *   POST /chat/seen {id}       this reader has read as far as that
 *   POST /chat/{id}/like       like that message  ·  /like/off  take it back
 *
 * Signed in and inside the clinic's own group, and **not** behind
 * EnsureClinicOwner: a colleague invited into the practice is half the point
 * of there being a conversation at all.
 *
 * Nothing here takes a clinic or an author from the request: both are the
 * session's (`$request->user()`, `App\Support\Tenant`), so the body carries
 * the words and nothing else that matters. `after`, `before`, `id` and
 * `reply_to` are read as ids by the service, which treats anything that is not
 * a positive whole number as though it were not given — and `reply_to` is
 * looked for inside the session's own room [331], so it can name no other
 * practice's message.
 *
 * Thin, and the service is injected per action rather than in the
 * constructor — safe under Octane, no stale per-request state.
 */
class ChatController extends Controller
{
    public function index(Request $request, ChatService $chat): JsonResponse
    {
        $user = $request->user();
        $messages = $chat->messages($request->query('after'), $request->query('before'));

        return response()->json([
            'messages' => $messages,
            // The likes of what the browser will be holding: the window it
            // says it is drawing, and the messages going back with this answer
            // [332]. The service decides which of the two is the lower.
            'likes' => $chat->likes($request->query('likes_from'), $messages),
            'unread' => $chat->unread($user),
        ]);
    }

    public function store(Request $request, ChatService $chat): JsonResponse
    {
        return response()->json([
            'message' => $chat->send($request->user(), $request->input('body'), $request->input('reply_to')),
        ], 201);
    }

    public function seen(Request $request, ChatService $chat): JsonResponse
    {
        return response()->json(['unread' => $chat->seen($request->user(), $request->input('id'))]);
    }

    /**
     * Like a message [332], and take the like back — two addresses rather than
     * one toggle, because which way the press goes is the browser's to say and
     * a toggle worked out here would turn two presses of a slow button into a
     * like and an unlike.
     *
     * Both answer with the message's likes as they now are, so the browser
     * draws what is stored rather than what it hoped.
     */
    public function like(string $id, Request $request, ChatService $chat): JsonResponse
    {
        return response()->json(['likes' => $chat->setLike($request->user(), $id, true)]);
    }

    public function unlike(string $id, Request $request, ChatService $chat): JsonResponse
    {
        return response()->json(['likes' => $chat->setLike($request->user(), $id, false)]);
    }
}
