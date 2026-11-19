<?php

namespace App\Support;

use App\Http\Middleware\SetLocale;
use App\Services\DeliveryService;

/**
 * The two things every message VetPal sends settles the same way, whichever
 * of them it is — to an animal's owner (App\Mail\OwnerNotice — an
 * appointment, a reminder, an appointment called off;
 * App\Mail\OwnerEmailConfirmation — "is this your address?") or to a
 * colleague the clinic has asked to join it (App\Mail\ClinicInvitation).
 * They live here so the three can't drift apart.
 *
 * The language: the clinic's own. For an owner that is the best guess at its
 * clients' — nothing in VetPal knows an owner's language, there being nowhere
 * to ask; for someone the clinic is inviting it is simply the language that
 * clinic works in. While this is being developed, `mail.locale` writes every
 * message in one language whatever the clinic reads (config/mail.php).
 *
 * The recipient: while email goes to the test address (the administrator's
 * «test», App\Services\DeliveryService [354]), every message of the whole
 * application goes to that one address, the recipient replaced outright — so
 * the address it was really for goes in front of the subject, or a mailbox
 * full of them says nothing about who each was for.
 */
final class OutgoingMail
{
    /** The language a clinic's post is written in, to its owners or to a colleague. */
    public static function language(mixed $clinicLocale): string
    {
        $forced = config('mail.locale');
        if (is_string($forced) && in_array($forced, SetLocale::LOCALES, true)) {
            return $forced;
        }
        $locale = is_string($clinicLocale) ? $clinicLocale : '';

        return in_array($locale, SetLocale::LOCALES, true) ? $locale : app()->getLocale();
    }

    /** «[maria@example.com] » in front of a subject, while everything goes to one address. */
    public static function intendedFor(mixed $address): string
    {
        $to = is_string($address) ? trim($address) : '';

        return app(DeliveryService::class)->redirect('email') !== null && $to !== '' ? "[$to] " : '';
    }
}
