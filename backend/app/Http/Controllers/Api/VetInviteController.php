<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\VetInviteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sending an appointment to its vet as a calendar invitation
 * (App\Services\VetInviteService):
 *   GET  /appointments/{id}/vet-invite?vet=   what the card and the question before a change draw from
 *                                             (`vet`: the vet it is about to be given to)
 *   POST /appointments/{id}/vet-invite {renew?}   send it — or, cancelled, call it off in the vet's calendar;
 *                                                 `renew`: an update goes as the cancellation, then the updated invitation
 *   POST /appointments/{id}/vet-invite/withdraw   take it off the calendar of the vet it was sent to
 */
class VetInviteController extends Controller
{
    public function state(Request $request, VetInviteService $invites, string $id): JsonResponse
    {
        $vet = $request->query('vet');

        return response()->json(['data' => $invites->state($id, is_string($vet) ? $vet : null)]);
    }

    public function withdraw(Request $request, VetInviteService $invites, string $id): JsonResponse
    {
        $sent = $invites->withdraw($request->user()->clinicRow(), $id);

        return response()->json(['message' => __('The cancellation was sent to :email.', ['email' => $sent['email']]), ...$sent]);
    }

    public function send(Request $request, VetInviteService $invites, string $id): JsonResponse
    {
        $sent = $invites->send($request->user()->clinicRow(), $id, $request->boolean('renew'));
        $message = match (true) {
            $sent['cancel'] => __('The cancellation was sent to :email.', ['email' => $sent['email']]),
            // The cancellation went first, but what the clinic asked for is the update [423].
            $sent['renewed'] => __('The updated invitation was sent to :email.', ['email' => $sent['email']]),
            default => __('The invitation was sent to :email.', ['email' => $sent['email']]),
        };

        return response()->json(['message' => $message, ...$sent]);
    }
}
