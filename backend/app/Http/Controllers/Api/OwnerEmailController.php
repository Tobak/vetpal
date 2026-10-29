<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OwnerEmailService;
use Illuminate\Http\JsonResponse;

/**
 * Confirming an animal owner's email address (App\Services\OwnerEmailService).
 *
 * One route is the clinic's, and needs a login like everything else:
 *   POST /owners/{id}/email-confirmation   send the owner the link again
 *
 * The other two are **public**, and have to be: whoever opens the link out of
 * their mail has no account here and never will. They carry no clinic and no
 * record code — codes repeat between clinics — only the token, which is the
 * one thing that finds the row:
 *   GET  /owner-email/{token}           what this link is for, so the page can ask properly
 *   POST /owner-email/{token}/confirm   the owner says the address is theirs
 *
 * The reading one is separate from the confirming one on purpose: mail
 * readers, scanners and link checkers follow a link in a message by
 * themselves, and confirming on a GET would have them answering for the
 * owner. So the link opens a page, and a person presses the button on it.
 * Both are throttled, there being no session to hold a guess down.
 */
class OwnerEmailController extends Controller
{
    /**
     * Send the link again, to the address the record has now — what the
     * owner's card offers while the address is unconfirmed. A fresh link
     * every time, which also stops the one before it.
     */
    public function send(OwnerEmailService $emails, string $id): JsonResponse
    {
        $sent = $emails->send($id);

        return response()->json(['message' => __('A confirmation message was sent to :email.', ['email' => $sent['email']]), ...$sent]);
    }

    /** What the link is for: whose address, and which clinic is asking. */
    public function show(OwnerEmailService $emails, string $token): JsonResponse
    {
        return response()->json($emails->look($token));
    }

    /** The owner presses the button: the address is confirmed and the link is spent. */
    public function confirm(OwnerEmailService $emails, string $token): JsonResponse
    {
        $done = $emails->confirm($token);

        return response()->json(['message' => __('Thank you! Your email address is confirmed.'), ...$done]);
    }
}
