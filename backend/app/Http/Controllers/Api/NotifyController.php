<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NotifyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Telling an animal's owner about an appointment or about one occurrence of a
 * reminder, from the calendar and the dashboard:
 *   POST /notify/sms    {about, id}   one SMS off the clinic's own; the row is marked, and nothing else happens
 *   POST /notify/email  {about, id}   an email (in every plan, nothing counted); the row is marked
 *
 * `about` is 'appointment' or 'notification' and `id` that row's own
 * (A001…, or an occurrence's number). Sending again is allowed on purpose —
 * the stamp is the last time the owner was told — and is what the "Resend"
 * button does. Nothing actually leaves yet: see App\Services\NotifyService.
 */
class NotifyController extends Controller
{
    public function __construct(private NotifyService $notify) {}

    public function sms(Request $request): JsonResponse
    {
        $sent = $this->send($request, 'sms');

        return response()->json(['message' => __('SMS sent. :left left.', ['left' => $sent['sms_left']]), ...$sent]);
    }

    public function email(Request $request): JsonResponse
    {
        return response()->json(['message' => __('Email sent.'), ...$this->send($request, 'email')]);
    }

    /** What the two have in common; what may be sent is checked by App\Services\NotifyService. */
    private function send(Request $request, string $channel): array
    {
        return $this->notify->send($request->user(), $channel, $request->input('about'), $request->input('id'));
    }
}
