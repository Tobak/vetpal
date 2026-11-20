<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An appointment sent to its vet as a calendar invitation — the first one, an
 * update after it has changed, or the cancellation. The message says it in
 * words, with everything the appointment holds; the attached `invite.ics`
 * (App\Support\CalendarInvite) is what Gmail, Outlook and Apple Mail turn
 * into an event with its own «add to calendar», and an update or a
 * cancellation **replaces** the event the vet already has (same UID).
 *
 * The attachment's type carries the method (`text/calendar; method=REQUEST`):
 * that is what a mail reader looks for before it draws the message as an
 * invitation rather than as a file.
 *
 * In the clinic's language, from the clinic by name, and an answer goes to
 * the clinic's own address — the vet answering «I can't at 11» is answering
 * the practice, not the no-reply box.
 */
class VetInvitation extends Mailable
{
    /**
     * @param  object  $row  as App\Repositories\VetInviteRepository::find reads it, `patient`, `room`,
     *                       `end_time` and `address` already settled by App\Services\VetInviteService
     * @param  string  $ics  the event, as App\Support\CalendarInvite::write wrote it
     * @param  bool  $cancel  the appointment is off: the event goes from the vet's calendar
     * @param  bool  $updated  the vet was sent it before and it has changed: the event moves
     */
    public function __construct(
        public readonly object $row,
        public readonly string $clinic,
        public readonly string $ics,
        public readonly bool $cancel = false,
        private readonly string $answerTo = '',
        public readonly bool $updated = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->clinic),
            replyTo: $this->answerTo === '' ? [] : [new Address($this->answerTo, $this->clinic)],
            subject: OutgoingMail::intendedFor($this->row->vet_email ?? null).$this->words()['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.vet-invitation', with: $this->words());
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->ics, $this->cancel ? 'cancel.ics' : 'invite.ics')
                ->withMime('text/calendar; method='.($this->cancel ? 'CANCEL' : 'REQUEST').'; charset=UTF-8'),
        ];
    }

    /**
     * Everything the message says, in the language it is being sent in: what
     * happened, the appointment in full, and what to do with the attachment.
     *
     * @return array{subject: string, clinic: string, greeting: string, lines: list<string>, details: list<string>, after: string, regards: string, footer: string}
     */
    public function words(): array
    {
        $of = self::of($this->row, $this->clinic);

        [$subject, $line, $after] = match (true) {
            $this->cancel => [
                __('Cancelled: appointment for :patient on :date', $of),
                __('The appointment for :patient on :date at :time has been cancelled.', $of),
                __('Open the attached invitation to take it off your calendar.'),
            ],
            $this->updated => [
                __('Updated: appointment for :patient on :date at :time', $of),
                __('The appointment for :patient has changed. These are its details now.', $of),
                __('Open the attached invitation to move it in your calendar.'),
            ],
            default => [
                __('Appointment for :patient on :date at :time', $of),
                $of['owner'] === ''
                    ? __(':patient has an appointment with you at :clinic on :date at :time.', $of)
                    : __(':patient (:owner) has an appointment with you at :clinic on :date at :time.', $of),
                __('Open the attached invitation to add it to your calendar.'),
            ],
        };

        return [
            'subject' => $subject,
            'clinic' => $this->clinic,
            'greeting' => __('Dear :owner,', ['owner' => (string) ($this->row->vet ?? '')]),
            'lines' => [$line],
            'details' => self::details($this->row, $this->clinic),
            'after' => $after,
            'regards' => __('Kind regards,'),
            'footer' => __('You are receiving this message because :clinic has you as the vet of this appointment.', $of),
        ];
    }

    /**
     * The appointment in full, one «Label: value» a line, in the language
     * being written — the message's list, and the calendar event's own
     * description (App\Services\VetInviteService), so the event carries it
     * too. What the appointment hasn't got is left out rather than left empty.
     *
     * @return list<string>
     */
    public static function details(object $row, string $clinic): array
    {
        $of = self::of($row, $clinic);
        $reason = trim((string) ($row->reason ?? ''));
        $room = trim((string) ($row->room ?? ''));
        $address = trim((string) ($row->address ?? ''));
        $vet = trim((string) ($row->vet ?? ''));

        return array_values(array_filter([
            __('Date: :date', $of),
            __('Time: :time', ['time' => $of['time'].($of['until'] === '' ? '' : '–'.$of['until'])]),
            $of['patient'] === '' ? '' : __('Patient: :patient', $of),
            $of['owner'] === '' ? '' : __('Owner: :owner', $of),
            $reason === '' ? '' : __('Reason: :reason', ['reason' => $reason]),
            $vet === '' ? '' : __('Vet: :vet', ['vet' => $vet]),
            $room === '' ? '' : __('Room: :room', ['room' => $room]),
            // Not the appointment's code [426]: it is the app's own bookkeeping
            // and says nothing to the vet.
            $address === '' ? '' : __('Address: :address', ['address' => $clinic.', '.$address]),
        ], fn (string $line) => $line !== ''));
    }

    /**
     * What every sentence is filled in with. The date as the owner's message
     * writes it: the language's own long date, no weekday.
     *
     * @return array{patient: string, owner: string, clinic: string, date: string, time: string, until: string}
     */
    private static function of(object $row, string $clinic): array
    {
        $at = CarbonImmutable::parse((string) $row->start_time);
        $end = ($row->end_time ?? null) === null ? null : CarbonImmutable::parse((string) $row->end_time);

        return [
            'patient' => (string) ($row->patient ?? ''),
            'owner' => (string) ($row->owner ?? ''),
            'clinic' => $clinic,
            'date' => $at->locale(app()->getLocale())->isoFormat('LL'),
            'time' => $at->format('H:i'),
            'until' => $end?->format('H:i') ?? '',
        ];
    }
}
