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
 *
 * The same link, `welcome`, is how a clinic that signed itself up chooses its
 * first password: sign-up takes no password, so an account exists only for
 * somebody who reads mail at its address.
 */
class PasswordResetLink extends Mailable
{
    /**
     * @param  string  $address  the address the account signs in with
     * @param  string  $link  the one-time link
     * @param  int  $minutes  how long that link is good for
     * @param  bool  $welcome  a new account's first password, not a forgotten one
     */
    public function __construct(
        public readonly string $address,
        public readonly string $link,
        public readonly int $minutes,
        public readonly bool $welcome = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name')),
            // While every message goes to one address, the subject says which it was really for.
            subject: OutgoingMail::intendedFor($this->address).($this->welcome ? __('Welcome to VetPal') : __('Your VetPal password')),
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
        if ($this->welcome) {
            return [
                'link' => $this->link,
                'greeting' => __('Hello,'),
                'lines' => [__('Your VetPal account is ready: a clinic of your own, which only you can see. Follow the link below to choose its password, then sign in.')],
                'button' => __('Choose your password'),
                'regards' => __('Kind regards,'),
                'footer' => __('The link works once, and only for the next :minutes minutes; after that, ask for a new one with «Forgot your password?» on the sign-in page. Did you not sign up? Then ignore this message.',
                    ['minutes' => $this->minutes]),
            ];
        }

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
