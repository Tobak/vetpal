<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * «Come and work in our clinic» — the one-time link that turns an address
 * into a user of a clinic (App\Services\ClinicUserService).
 *
 * Like the rest of a clinic's post (App\Mail\OwnerNotice,
 * App\Mail\OwnerEmailConfirmation) it comes from the clinic by name, with
 * the clinic's own address to reply to, and is written in the clinic's
 * language — which is the language the person will find the app in. The
 * clinic's name is its own and is never translated.
 *
 * It says who is asking and what the link does, and nothing else: there is
 * no account yet, and nothing of the clinic's records may be shown to an
 * address that has not answered.
 */
class ClinicInvitation extends Mailable
{
    /**
     * @param  string  $clinic  the clinic's name — who it is from, and who signs it
     * @param  string  $address  the address being invited (the one it is sent to)
     * @param  string  $link  the one-time link
     * @param  int  $days  how long that link is good for
     * @param  string  $answerTo  the clinic's own address, where an answer goes
     */
    public function __construct(
        public readonly string $clinic,
        public readonly string $address,
        public readonly string $link,
        public readonly int $days,
        private readonly string $answerTo = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->clinic),
            replyTo: $this->answerTo === '' ? [] : [new Address($this->answerTo, $this->clinic)],
            // While every message goes to one address, the subject says which it was really for.
            subject: OutgoingMail::intendedFor($this->address).__(':clinic invites you to join them on VetPal', ['clinic' => $this->clinic]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.clinic-invitation', with: $this->words());
    }

    /**
     * Everything the message says, in the language it is being sent in, so it
     * can be read without rendering anything.
     *
     * @return array{clinic: string, link: string, greeting: string, lines: list<string>, button: string, regards: string, footer: string}
     */
    public function words(): array
    {
        return [
            'clinic' => $this->clinic,
            'link' => $this->link,
            'greeting' => __('Hello,'),
            'lines' => [
                __(':clinic uses VetPal to run their practice, and would like you to work in it with them.', ['clinic' => $this->clinic]),
                __('Follow the link below to choose a name and a password. You will then see everything the clinic does — its patients, its calendar and its records.'),
            ],
            'button' => __('Join :clinic', ['clinic' => $this->clinic]),
            'regards' => __('Kind regards,'),
            'footer' => __('The link works once, and only for the next :days days; ask the clinic for a new one if it no longer works. Were you not expecting this message? Then ignore it: nothing is created until someone follows the link.',
                ['days' => $this->days]),
        ];
    }
}
