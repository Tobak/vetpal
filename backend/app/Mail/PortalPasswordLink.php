<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The one-time link that lets an animal's owner set a password for the portal
 * — the whole of signing up, and of forgetting a password
 * (App\Services\PortalAuthService).
 *
 * It comes from VetPal and not from a clinic, which is the one of these
 * messages that does: the address may be listed by several practices, so no
 * clinic is the sender, and saying which ones do list it would tell whoever
 * reads the mailbox who their vets are. It names no clinic, no pet and no
 * record for the same reason — the page behind the link, once a password is
 * set, is where any of that is seen.
 *
 * $exists is why the wording differs: the link is one flow for an account that
 * has still to be made and one whose password has been forgotten, and a
 * message saying "choose a password" to somebody who has an account reads like
 * a break-in.
 */
class PortalPasswordLink extends Mailable
{
    /**
     * @param  string  $address  the address it is sent to (the one that proves itself)
     * @param  string  $link  the one-time link
     * @param  int  $days  how long that link is good for
     * @param  bool  $exists  whether there is already an account for the address
     */
    public function __construct(
        public readonly string $address,
        public readonly string $link,
        public readonly int $days,
        public readonly bool $exists = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name')),
            // While every message goes to one address, the subject says which it was really for.
            subject: OutgoingMail::intendedFor($this->address).($this->exists
                ? __('Your VetPal password')
                : __('Your pets on VetPal')),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.portal-password-link', with: $this->words());
    }

    /**
     * Everything the message says, in the language it is being sent in, so it
     * can be read without rendering anything.
     *
     * @return array{link: string, greeting: string, lines: list<string>, button: string, regards: string, footer: string}
     */
    public function words(): array
    {
        return [
            'link' => $this->link,
            'greeting' => __('Hello,'),
            'lines' => $this->exists
                ? [__('Someone asked for a new password for your VetPal account. Follow the link below to choose one.')]
                : [
                    __('Your vet keeps your animals\' records in VetPal, and you can read them yourself.'),
                    __('Follow the link below to choose a password. You will then see your pets, their appointments, the reminders they are due, their visits and any document your vet has shared with you.'),
                ],
            'button' => $this->exists ? __('Choose a new password') : __('Choose a password'),
            'regards' => __('Kind regards,'),
            'footer' => __('The link works once, and only for the next :days days. Did you not ask for this message? Then ignore it: nothing changes until someone follows the link.',
                ['days' => $this->days]),
        ];
    }
}
