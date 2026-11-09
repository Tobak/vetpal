<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The messages people send us (administrators only,
 * App\Http\Middleware\EnsureAdmin):
 *   GET   /admin/messages?source&status&q&offset&limit   newest first, with the counts per status
 *   PATCH /admin/messages/{id}  {status?, reply?}        mark unread / read / answered; an answer marks it answered
 *
 * `source` left out is **both** of them — the app's and the landing page's in
 * one list, which the panel filters by hand. It used to default to the app's,
 * and a message from the landing page was a tab away rather than a filter.
 */
class AdminMessageController extends Controller
{
    public function index(Request $request, MessageService $messages): JsonResponse
    {
        $text = fn (string $key) => is_string($v = $request->query($key)) && $v !== '' ? $v : null;

        return response()->json($messages->list($text('source'), $text('status'),
            $request->only(['q', 'offset', 'limit'])));
    }

    public function update(Request $request, int $id, MessageService $messages): JsonResponse
    {
        $text = fn (string $key) => is_string($v = $request->input($key)) ? $v : null;

        return response()->json(['data' => $messages->update($id, $text('status'), $text('reply'))]);
    }
}
