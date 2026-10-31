<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OwnerMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A message the clinic has written itself to one animal's owner, from the
 * owner's own card (App\Services\OwnerMessageService):
 *   POST /owners/{id}/message  {subject, message}
 *
 * Its own route rather than one of /notify's, because it is not the same kind
 * of thing: /notify/{channel} tells an owner about a record and marks that
 * record as told, while this is the clinic's own words about nothing in the
 * database — there is no `about`, no `id` of a thing, and nothing to mark
 * afterwards. Email only, which is why the channel is not in the path.
 */
class OwnerMessageController extends Controller
{
    public function send(Request $request, OwnerMessageService $messages, string $id): JsonResponse
    {
        $sent = $messages->send($id, $request->input('subject'), $request->input('message'));

        return response()->json(['message' => __('Your message was sent to :email.', ['email' => $sent['email']]), ...$sent]);
    }
}
