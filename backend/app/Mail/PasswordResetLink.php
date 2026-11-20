<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The one-time link that lets a clinic's person choose a new password, asked
 * for from the login page (App\Services\PasswordResetService). From VetPal
 * itself: it is about the account, not anything a clinic wrote.
 */
class PasswordResetLink extends Mailable
{
    /**
     * @param  string  $address  the address the account signs in with
     * @param  string  $link  the one-time link
     * @param  int  $minutes  how long that link is good for
     */
    public function __construct(
        public readonly string $address,
        public readonly string $link,
        public readonly int $minutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name')),
            // While every message goes to one address, the subject says which it was really for.
            subject: OutgoingMail::intendedFor($this->address).__('Your VetPal password'),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.password-reset-link', with: $this->words());
    }

    /**
     * Everything the message says, in the language it is being sent in.
     *
     * @return array{link: string, greeting: string, lines: list<string>, button: string, regards: string, footer: string}
     */
    public function words(): array
    {
        return [
            'link' => $this->link,
            'greeting' => __('Hello,'),
            'lines' => [__('Someone asked for a new password for your VetPal account. Follow the link below to choose one.')],
            'button' => __('Choose a new password'),
            'regards' => __('Kind regards,'),
            'footer' => __('The link works once, and only for the next :minutes minutes. Did you not ask for this message? Then ignore it: your password stays as it is.',
                ['minutes' => $this->minutes]),
        ];
    }
}
