<?php

namespace App\Mail;

use App\Support\OutgoingMail;
use App\Support\Registry;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * One of the clinic's own clients has asked for an appointment in the owners'
 * portal (App\Services\AppointmentRequestService).
 *
 * The one message VetPal sends **to a practice about its own records**, which
 * is what makes it the odd one in this folder: everything else here is
 * addressed to an owner or to somebody being invited in. So it is in the
 * clinic's language and not a guess at anybody's, and it is sent from VetPal
 * rather than in the clinic's name — nobody is impersonated by it.
 *
 * It names the pet, the day asked for, the part of the day and how soon, and
 * it carries no hour, there being none: the clinic reads the request and
 * books the hour itself. The owner's own words — the reason — are the one
 * untranslated thing in it, and are escaped like any other value.
 *
 * It is best effort. The request is already written when this is sent and the
 * dashboard is where the clinic reliably sees it, so a mail server that is
 * down costs the practice some speed and the owner nothing at all.
 */
class AppointmentRequested extends Mailable
{
    /**
     * @param  string  $clinic  the practice's own name, for the greeting and the subject
     * @param  string  $address  the address it is sent to (named in the subject while everything goes to one box)
     * @param  string  $pet  the animal it is about, by name
     * @param  string  $preferred  the day asked for, Y-m-d
     * @param  ?string  $second  a second day, if one was given
     * @param  string  $partOfDay  one of the Registry's part_of_day options
     * @param  string  $urgency  one of the Registry's urgency options
     * @param  string  $reason  the owner's own words; may be empty
     */
    public function __construct(
        public readonly string $clinic,
        public readonly string $address,
        public readonly string $pet,
        public readonly string $preferred,
        public readonly ?string $second,
        public readonly string $partOfDay,
        public readonly string $urgency,
        public readonly string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: OutgoingMail::intendedFor($this->address)
                .__('Appointment request: :pet', ['pet' => $this->pet]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.appointment-requested', with: $this->words());
    }

    /**
     * Everything the message says, so it can be read without rendering
     * anything — which is how the tests read it.
     *
     * @return array{clinic: string, heading: string, lines: list<string>, reason: string, footer: string}
     */
    public function words(): array
    {
        $lines = [__('Day asked for: :day', ['day' => $this->preferred])];
        if ($this->second !== null) {
            $lines[] = __('Or: :day', ['day' => $this->second]);
        }
        $lines[] = __('Part of the day: :part', ['part' => self::option('part_of_day', $this->partOfDay)]);
        $lines[] = __('How soon: :urgency', ['urgency' => self::option('urgency', $this->urgency)]);

        return [
            'clinic' => $this->clinic,
            'heading' => __(':pet — an appointment has been asked for', ['pet' => $this->pet]),
            'lines' => $lines,
            'reason' => $this->reason,
            // Why there is no hour in any of the above, said once so nobody
            // goes looking for one.
            'footer' => __('The owner asked through the portal and chose no hour: the clinic books the time. Answer it on your dashboard.'),
        ];
    }

    /**
     * An option in words, read off the Registry itself and then translated:
     * the one place those words are written is the table's metadata, so the
     * message and the clinic's own form can never say a part of the day
     * differently.
     */
    private static function option(string $field, string $value): string
    {
        $options = Registry::get('appointment_requests')['fields'][$field]['options'];

        return __($options[$value] ?? $options[array_key_first($options)]);
    }
}
