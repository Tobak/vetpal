<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\NotifyRepository;

/**
 * Telling an animal's owner about an appointment, or about one occurrence of
 * a reminder — by SMS or by email, from the calendar and the dashboard.
 *
 * Each channel keeps its own stamp on the row (sms_sent_at, email_sent_at),
 * so both ends can see what the owner has already heard and send it again on
 * purpose rather than by accident. Sending again overwrites the stamp: it is
 * the last time we told them, not the first.
 *
 * An SMS is counted against what the clinic has (App\Services\SmsService);
 * email is in every plan and costs nothing (plans.txt). Neither actually
 * leaves yet — there is no SMS provider and MAIL_MAILER=log — so this counts
 * the SMS, marks the row, and does nothing else. When either is connected,
 * this is where the message is handed over.
 */
class NotifyService
{
    /** Record IDs are at most this long (App\Support\Registry::ID_LENGTH); a notification's is a number. */
    private const MAX_ID = 30;

    public function __construct(private NotifyRepository $rows, private SmsService $sms) {}

    /**
     * Tell the owner about it through $channel ('sms' | 'email'): one SMS off
     * what the clinic has, or an email, and the row marked with the time.
     *
     * @return array{about: string, id: string, channel: string, sent_at: string, sms_left: int|null}
     *
     * @throws RecordException 404 an appointment or occurrence this clinic doesn't have, 422 anything else
     */
    public function send(User $user, mixed $channel, mixed $about, mixed $id): array
    {
        $key = is_string($id) || is_int($id) ? trim((string) $id) : '';
        if (! is_string($channel) || ! isset(NotifyRepository::CHANNELS[$channel])
            || ! is_string($about) || ! isset(NotifyRepository::ABOUT[$about])
            || $key === '' || mb_strlen($key) > self::MAX_ID) {
            throw new RecordException([__('Nothing to send: this is not an appointment or a reminder we know.')]);
        }
        // It has to be one of this clinic's, and it is looked up before anything is spent.
        if ($this->rows->sentAt($about, $key) === null) {
            throw RecordException::notFound();
        }
        // The SMS is counted first: one the clinic can't pay for is not sent, and
        // nothing is then marked as told to the owner.
        $left = $channel === 'sms' ? $this->sms->spendOne($user) : null;
        $at = now()->format('Y-m-d H:i:s');
        $this->rows->stamp($about, $key, $channel, $at);

        return [
            'about' => $about, 'id' => $key, 'channel' => $channel,
            'sent_at' => substr($at, 0, 16), 'sms_left' => $left,
        ];
    }
}
