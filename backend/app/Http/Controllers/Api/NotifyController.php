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
 *   POST /notify/email  {about, id}   an email to the owner (in every plan, nothing counted); the row is marked
 *
 * `about` is 'appointment' or 'notification' and `id` that row's own
 * (A001…, or an occurrence's number). Sending again is allowed on purpose —
 * the stamp is the last time the owner was told — and is what the "Resend"
 * button does. The email really goes out (App\Mail\OwnerNotice); the SMS does
 * not yet, there being no provider. See App\Services\NotifyService.
 *
 * And a whole day at once, from the dashboard's two buttons:
 *   POST /notify/all/{sms|email}  {date, fallback}
 * everyone not yet told about that day's appointments and the reminders due
 * over the five days from it; `fallback` also writes to the owners that
 * channel can't reach, through the other one. How many that would be is in
 * the dashboard's own payload (`notify`), so the buttons say it beforehand.
 *
 * And what the question before calling something off — or moving it — may
 * offer, `at` being the time it would be moved to:
 *   GET /notify/offer/{table}/{id}?at=  {sms, email}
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

    /**
     * A whole day at once. The reply says what went — by each channel, since
     * the fallback sends some of both — and what the clinic has left; what
     * couldn't be paid for is named rather than passed over, so nobody
     * believes an owner was written to who wasn't.
     */
    public function all(Request $request, string $channel): JsonResponse
    {
        // The vet the dashboard was filtered to, so a day's sending covers exactly
        // the two lists the clinic was looking at and nobody else's owners.
        $vet = $request->input('vet');
        $sent = $this->notify->sendAll($request->user()->clinicRow(), $channel, $request->input('date'), $request->input('fallback'),
            is_string($vet) && $vet !== '' ? $vet : null);
        $said = [];
        if ($sent['sms'] > 0) {
            $said[] = __('SMS sent: :count.', ['count' => $sent['sms']]);
        }
        if ($sent['email'] > 0) {
            $said[] = __('Emails sent: :count.', ['count' => $sent['email']]);
        }
        if ($said === []) {
            $said[] = __('Nothing to send: every owner has already been told.');
        }
        if ($sent['unpaid'] > 0) {
            $said[] = __('No SMS left: :count were not sent.', ['count' => $sent['unpaid']]);
        } elseif ($sent['sms_left'] !== null) {
            $said[] = __(':count SMS left.', ['count' => $sent['sms_left']]);
        }
        if ($sent['failed'] > 0) {
            $said[] = __('Emails not sent: :count.', ['count' => $sent['failed']]);
        }

        return response()->json(['message' => implode(' ', $said), ...$sent]);
    }

    /**
     * Which channels the app may offer for writing to the owner about a change
     * to this record, before it is cancelled, deleted or moved: both false
     * unless they have already been told about it, and then only the ones that
     * still reach them — about `at`, the time it is being moved to, when the
     * app names one. Nothing is sent and nothing is counted by asking.
     */
    public function offer(Request $request, string $table, string $id): JsonResponse
    {
        return response()->json($this->notify->offer($table, $id, $request->query('at')));
    }

    /** What the two have in common; what may be sent is checked by App\Services\NotifyService. */
    private function send(Request $request, string $channel): array
    {
        return $this->notify->send($request->user()->clinicRow(), $channel, $request->input('about'), $request->input('id'));
    }
}
