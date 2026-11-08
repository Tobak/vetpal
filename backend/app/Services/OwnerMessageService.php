<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\OwnerMessage;
use App\Repositories\OwnerEmailRepository;
use App\Support\Notifiable;
use App\Support\OutgoingMail;
use App\Support\Tenant;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * A message the clinic has written itself to one animal's owner — its own
 * subject and its own words — sent by email from the owner's own card
 * (App\Mail\OwnerMessage).
 *
 * Everything else an owner is sent is about a record: an appointment, one
 * occurrence of a reminder, an appointment called off
 * (App\Services\NotifyService), or the address itself
 * (App\Services\OwnerEmailService). This one is about nothing in the
 * database, which is the whole of the difference and the reason it is a
 * service of its own:
 *
 *   nothing is **stamped**. The ticks live on the record the owner was told
 *     about (appointments.email_sent_at and the like) and there is no such
 *     record here, so there is nowhere to write "told" and nothing a second
 *     message would be a "resend" of. Two messages are two messages.
 *   nothing is **dated**, so the rule that refuses what has already passed
 *     (App\Support\Notifiable::hasPassed) has nothing to ask about: a message
 *     the clinic typed just now is about now.
 *
 * What does hold, exactly as everywhere else, is who may be written to: an
 * owner of **this** clinic (Tenant), with an address, and one **they have
 * confirmed** — the clinic types an address in, the owner is the one who can
 * say it is theirs, and until they have said so nothing of ours goes there
 * (App\Support\Notifiable::byEmail, and the card greys its own button out for
 * the same answer, so a refusal here is the rare one that got past it).
 *
 * The message is handed to the mailer and that is all: there is no row to
 * mark afterwards, so the only thing to report is whether it went. One the
 * mail server refused is said so plainly rather than being counted as sent.
 *
 * Email only. An SMS would be the same shape — one really goes out now
 * (App\Services\SmsGateway) — but a custom one wants a length the clinic can
 * see as it types, since 160 characters is one message and the next character
 * is a second, and a count against what it has bought.
 */
class OwnerMessageService
{
    /** As long a subject as a mail reader will show, and no longer. */
    public const MAX_SUBJECT = 150;

    /** The same as a message to whoever runs VetPal (App\Services\MessageService). */
    public const MAX_MESSAGE = 5000;

    public function __construct(private OwnerEmailRepository $owners) {}

    /**
     * Write to the owner, in the clinic's name. The order is the clinic's own
     * input first and the owner's state after it: an empty subject is
     * something the clinic can put right in the box it is looking at, so it is
     * told that rather than being told about the address.
     *
     * @return array{owner: string, email: string, sent_at: string}
     *
     * @throws RecordException 404 an owner this clinic hasn't got, 422 nothing written, too long, no address, unconfirmed, or the mail was refused
     */
    public function send(string $ownerId, mixed $subject, mixed $message): array
    {
        $owner = $this->owners->find($ownerId) ?? throw RecordException::notFound();
        $heading = self::oneLine($subject);
        $body = self::text($message);
        if (! Notifiable::hasEmail($owner->email)) {
            throw new RecordException([__('This owner has no email, so nothing can be sent by email.')]);
        }
        // An address only the clinic has vouched for is not an address to write to.
        if (! Notifiable::byEmail($owner->email, $owner->email_confirmed_as)) {
            throw new RecordException([__('This owner has not confirmed their email address yet, so nothing can be sent to it.')]);
        }
        $clinic = $this->owners->clinic(Tenant::id());
        $address = (string) $owner->email;
        try {
            Mail::to($address)
                ->locale(OutgoingMail::language($clinic->locale ?? null))
                ->send(new OwnerMessage(
                    clinic: (string) ($clinic->name ?? config('app.name')),
                    address: $address,
                    heading: $heading,
                    body: $body,
                    answerTo: self::answerTo($clinic),
                ));
        } catch (Throwable $e) {
            // The clinic pressed the button and is waiting: it is told, and nothing
            // claims the owner was written to. The SMTP code goes to the log alone.
            report($e);
            throw new RecordException([__('The email could not be sent. Please try again.')]);
        }
        Acted::dispatch('owner_messaged', 'owners', $ownerId, detail: mb_substr($heading, 0, 200));

        return ['owner' => (string) $owner->name, 'email' => $address,
            'sent_at' => now()->format('Y-m-d H:i')];
    }

    /** Where an answer goes: the clinic's own address, when it has one worth replying to. */
    private static function answerTo(?object $clinic): string
    {
        $address = is_string($clinic->email ?? null) ? $clinic->email : null;

        return Notifiable::hasEmail($address) ? (string) $address : '';
    }

    /**
     * The subject: one line of it. A line break in a mail header is how a
     * header is ended, so they are turned into spaces rather than refused —
     * a subject pasted out of a document is not a mistake worth a 422.
     */
    private static function oneLine(mixed $subject): string
    {
        $text = self::clean(is_string($subject) ? preg_replace('/\R/u', ' ', $subject) ?? '' : '');
        $text = trim(preg_replace('/ {2,}/u', ' ', $text) ?? '');
        if ($text === '') {
            throw new RecordException([__('Write a subject.')]);
        }
        if (mb_strlen($text) > self::MAX_SUBJECT) {
            throw new RecordException([__('The subject is longer than :max characters.', ['max' => self::MAX_SUBJECT])]);
        }

        return $text;
    }

    /** The message itself, as the clinic typed it: its line breaks are kept, nothing else is. */
    private static function text(mixed $message): string
    {
        $text = trim(self::clean(is_string($message) ? $message : ''));
        if ($text === '') {
            throw new RecordException([__('Write a message.')]);
        }
        if (mb_strlen($text) > self::MAX_MESSAGE) {
            throw new RecordException([__('The message is longer than :max characters.', ['max' => self::MAX_MESSAGE])]);
        }

        return $text;
    }

    /**
     * Control characters out, as every other text VetPal stores or sends has
     * them taken out (App\Services\RecordService::normalize). The line breaks
     * are left in: the message is paragraphed by them.
     */
    private static function clean(string $value): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    }
}
