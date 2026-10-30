<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * «Is this your address?» — the one message VetPal sends to an address nobody
 * has confirmed yet, carrying the one-time link that confirms it
 * (App\Services\OwnerEmailService). Every other message waits for that.
 *
 * Like the rest of an owner's post (App\Mail\OwnerNotice) it comes from the
 * clinic by name, with the clinic's own address to reply to, and is written
 * in the clinic's language; the owner's name is their own and is never
 * translated. The link is the only thing in it: there is nothing to tell them
 * about the pet, and nothing should be told until they have answered.
 */
class OwnerEmailConfirmation extends Mailable
{
    /**
     * @param  string  $owner  the owner's name, as the clinic has it
     * @param  string  $clinic  the clinic's name — who it is from, and who signs it
     * @param  string  $address  the address being confirmed (the one it is sent to)
     * @param  string  $link  the one-time link
     * @param  int  $days  how long that link is good for
     * @param  string  $answerTo  the clinic's own address, where an answer goes
     */
    public function __construct(
        public readonly string $owner,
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
            subject: OutgoingMail::intendedFor($this->address).__('Is this your email address?'),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.owner-email-confirmation', with: $this->words());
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
            'greeting' => __('Dear :owner,', ['owner' => $this->owner]),
            'lines' => [
                __(':clinic would like to write to you about your animals — appointment reminders and the like.', ['clinic' => $this->clinic]),
                __('Please confirm that :email is your address. Until you do, nothing is sent to it.', ['email' => $this->address]),
            ],
            'button' => __('Confirm my email address'),
            'regards' => __('Kind regards,'),
            'footer' => __('The link works once, and only for the next :days days; ask the clinic for a new one if it no longer works. Were you not expecting this message? Then ignore it: nothing is sent to an address nobody has confirmed.',
                ['days' => $this->days]),
        ];
    }
}
