<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A message the clinic has written itself to one animal's owner: its own
 * subject, its own words (App\Services\OwnerMessageService).
 *
 * The other two an owner is sent are VetPal's words about the clinic's data —
 * an appointment, a reminder, an address to confirm (App\Mail\OwnerNotice,
 * App\Mail\OwnerEmailConfirmation) — and every word of those goes through
 * __(). This one is the other way round: the clinic typed it, so **nothing in
 * it is translated and nothing is added to it**. No greeting of ours over the
 * clinic's own, no «Kind regards» under a sign-off they have already written:
 * two of either is what a clinic would have to write around instead of simply
 * writing. The subject is theirs for the same reason.
 *
 * What the shell does add is the one line the clinic can't write for itself —
 * why the message arrived at all — and that line is translated, since it is
 * ours. It goes in the subcopy, under the message, where the other two put
 * theirs. The clinic's language is the only guess available for it: nothing
 * in VetPal knows an owner's (App\Support\OutgoingMail).
 *
 * Like the rest of an owner's post it comes from the clinic by name, with the
 * clinic's own address to reply to rather than the no-reply box it is sent
 * from — an owner answering this one is answering the clinic.
 */
class OwnerMessage extends Mailable
{
    /**
     * @param  string  $clinic  the clinic's name — who it is from, and whose line the footer is
     * @param  string  $address  the address it is sent to (named in the subject while everything goes to one box)
     * @param  string  $heading  the clinic's own subject, untranslated
     * @param  string  $body  the clinic's own message, untranslated
     * @param  string  $answerTo  the clinic's own address, where an answer goes
     */
    public function __construct(
        public readonly string $clinic,
        public readonly string $address,
        public readonly string $heading,
        public readonly string $body,
        private readonly string $answerTo = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->clinic),
            replyTo: $this->answerTo === '' ? [] : [new Address($this->answerTo, $this->clinic)],
            // The clinic's own subject. While every message goes to one address, the
            // subject says which it was really for, as the other two messages do.
            subject: OutgoingMail::intendedFor($this->address).$this->heading,
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.owner-message', with: $this->words());
    }

    /**
     * Everything the message says, so it can be read without rendering
     * anything: the clinic's own words as paragraphs, and our one line under
     * them. No greeting and no sign-off — see the class comment.
     *
     * @return array{clinic: string, lines: list<string>, footer: string}
     */
    public function words(): array
    {
        return [
            'clinic' => $this->clinic,
            'lines' => self::paragraphs($this->body),
            'footer' => __('You are receiving this message because :clinic has you as a client.', ['clinic' => $this->clinic]),
        ];
    }

    /**
     * The clinic's message as the paragraphs it was typed as. Markdown makes
     * a paragraph of a block of text and nothing of a single line break, so
     * every line is handed over as its own paragraph instead: the message
     * arrives broken where the clinic broke it. Blank lines between them are
     * spacing the paragraphs now carry themselves, so they fall away.
     *
     * @return list<string>
     */
    private static function paragraphs(string $body): array
    {
        $lines = preg_split('/\R/u', $body) ?: [];

        return array_values(array_filter(array_map('trim', $lines), fn (string $line) => $line !== ''));
    }
}
