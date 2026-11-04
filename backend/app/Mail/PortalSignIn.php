<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * «Your address is confirmed — your animals are in the portal» to an owner
 * who **already has an account** (App\Services\PortalAuthService::offerThePortal).
 *
 * It exists so that confirming an address always tells the owner something
 * about the portal, without ever sending a one-time password link to
 * somebody who did not ask for one: to a reader with an account,
 * App\Mail\PortalPasswordLink is the forgotten-password message, and
 * «somebody asked for a new password» is an alarming thing to receive for
 * having answered a confirmation. So this one carries **no token at all** —
 * only the address of the portal, where they sign in as they already do.
 *
 * Like its neighbour it names no clinic: an address may be listed by several
 * practices, and saying which would tell whoever reads the mailbox who the
 * owner's vets are.
 */
class PortalSignIn extends Mailable
{
    /**
     * @param  string  $address  the address that has just been confirmed (and where this goes)
     * @param  string  $link  the portal's own page — no token, nothing to spend
     */
    public function __construct(
        public readonly string $address,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name')),
            // While every message goes to one address, the subject says which it was really for.
            subject: OutgoingMail::intendedFor($this->address).__('Your email address is confirmed'),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.portal-sign-in', with: $this->words());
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
            'lines' => [
                __('Thank you — your vet now has an address they can reach you at.'),
                __('Your animals\' records are in VetPal, and you can read them whenever you like: your pets, their appointments, what they are due, their visits and anything your vet has shared with you.'),
            ],
            'button' => __('Read my animals\' records'),
            'regards' => __('Kind regards,'),
            'footer' => __('You already have a password for this, so there is nothing to set up. Forgotten it? Ask for a new one on the sign-in page.'),
        ];
    }
}
