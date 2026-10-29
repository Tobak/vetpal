<?php

namespace App\Support;

use App\Http\Middleware\SetLocale;

/**
 * The two things every message to an animal's owner settles the same way,
 * whichever of them it is (App\Mail\OwnerNotice — an appointment, a reminder,
 * an appointment called off; App\Mail\OwnerEmailConfirmation — "is this your
 * address?"). They live here so the two can't drift apart.
 *
 * The language: the clinic's own, that being the best guess at its clients' —
 * nothing in VetPal knows an owner's language, there being nowhere to ask.
 * While this is being developed, `mail.locale` writes every message in one
 * language whatever the clinic reads (config/mail.php).
 *
 * The recipient: while `mail.to.address` is set, Laravel sends every message
 * of the whole application to that one address, replacing the recipient
 * outright rather than adding one — so the address it was really for goes in
 * front of the subject, or a mailbox full of them says nothing about who each
 * was for. Both disappear the moment the two settings are cleared.
 */
final class OwnerMail
{
    /** The language a clinic's owners are written to in. */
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

        return config('mail.to.address') !== null && $to !== '' ? "[$to] " : '';
    }
}
