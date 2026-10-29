<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The email an animal's owner is sent: that their pet has an appointment,
 * that a reminder of theirs is due, or that an appointment is off.
 *
 * It is written in the clinic's own language (the locale is handed in and
 * Mailable::send wraps the whole building in it), it comes from the clinic by
 * name, and a reply goes to the clinic's own address rather than to the
 * no-reply box it is actually sent from — an owner who answers "can we make
 * it Thursday?" is answering the clinic.
 *
 * Nothing in it is the clinic's internal wording: the pet's name, the
 * reminder's title and the appointment's reason are the clinic's own data and
 * are never translated (as everywhere else here), while every word around
 * them goes through __().
 */
class OwnerNotice extends Mailable
{
    /** What the message is about: an appointment, a reminder's occurrence, or an appointment called off. */
    public const KINDS = ['appointment', 'notification', 'called_off'];

    /**
     * @param  string  $kind  one of KINDS
     * @param  object  $row  as App\Repositories\NotifyRepository reads it: owner, patient, detail, due_at
     * @param  string  $clinic  the clinic's name — who it is from, and who signs it
     * @param  string  $answerTo  the clinic's own address, where an answer goes
     */
    public function __construct(
        public readonly string $kind,
        public readonly object $row,
        public readonly string $clinic,
        private readonly string $answerTo = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->clinic),
            replyTo: $this->answerTo === '' ? [] : [new Address($this->answerTo, $this->clinic)],
            subject: $this->intendedFor().$this->words()['subject'],
        );
    }

    /**
     * While every message is being sent to one address instead of to the
     * owners (`mail.to.address`, see config/mail.php), the address it was
     * really for goes in front of the subject: Laravel replaces the recipient
     * outright, so without it a mailbox of them says nothing about who each
     * one was for. Empty — and the subject the owner's own — as soon as that
     * setting is cleared.
     */
    private function intendedFor(): string
    {
        $to = (string) ($this->row->owner_email ?? '');

        return config('mail.to.address') !== null && $to !== '' ? "[$to] " : '';
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.owner-notice', with: $this->words());
    }

    /**
     * Everything the message says, in the language it is being sent in: the
     * subject, the paragraphs in order, and the line under them saying why it
     * arrived. Built here rather than in the view so it can be read without
     * rendering anything.
     *
     * @return array{subject: string, clinic: string, greeting: string, lines: list<string>, regards: string, footer: string}
     */
    public function words(): array
    {
        $patient = (string) ($this->row->patient ?? '');
        $detail = trim((string) ($this->row->detail ?? ''));
        $date = $this->date();
        $time = $this->time();
        $of = ['patient' => $patient, 'clinic' => $this->clinic, 'date' => $date, 'time' => $time, 'title' => $detail];

        $subject = match ($this->kind) {
            'notification' => $detail === ''
                ? __('Reminder for :patient', $of)
                : __('Reminder for :patient: :title', $of),
            'called_off' => __('Cancelled: appointment for :patient on :date', $of),
            default => __('Appointment for :patient on :date', $of),
        };
        $lines = match ($this->kind) {
            'notification' => [
                $detail === ''
                    ? __(':patient is due for a visit on :date.', $of)
                    : __(':patient is due for :title on :date.', $of),
                __('Please call us to arrange a visit.'),
            ],
            'called_off' => [
                __('The appointment for :patient on :date at :time has been cancelled.', $of),
                __('Please call us to arrange another time.'),
            ],
            default => array_values(array_filter([
                __(':patient has an appointment at :clinic on :date at :time.', $of),
                $detail === '' ? '' : __('Reason: :reason', ['reason' => $detail]),
                __('Please call us if that time does not suit you.'),
            ])),
        };

        return [
            'subject' => $subject,
            'clinic' => $this->clinic,
            'greeting' => __('Dear :owner,', ['owner' => (string) ($this->row->owner ?? '')]),
            'lines' => $lines,
            'regards' => __('Kind regards,'),
            'footer' => __('You are receiving this message because :clinic has you as the owner of :patient.', $of),
        ];
    }

    /**
     * The day it is due, written out as that language writes a date («2
     * Νοεμβρίου 2026», «2 de noviembre de 2026»): isoFormat's own long date,
     * not a format of ours, because the words around it are a translation and
     * only the language knows where its "de" goes. The weekday is left out on
     * purpose — in Greek it would turn «στις 2 Νοεμβρίου» into «στις Δευτέρα».
     */
    private function date(): string
    {
        return $this->due()?->locale(app()->getLocale())->isoFormat('LL') ?? '';
    }

    /** Its time of day — a reminder is due on a date and has none. */
    private function time(): string
    {
        return $this->kind === 'notification' ? '' : $this->due()?->format('H:i') ?? '';
    }

    /** Null rather than today for anything that isn't a date: a message is never dated by accident. */
    private function due(): ?CarbonImmutable
    {
        $at = $this->row->due_at ?? null;

        try {
            return is_string($at) && $at !== '' ? CarbonImmutable::parse($at) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
