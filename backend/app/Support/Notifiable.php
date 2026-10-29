<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Whether an owner can be told about something, and through which channel.
 * Two rules, and they hold wherever the question is asked — when a message is
 * sent (App\Services\NotifyService) and when the calendar and the dashboard
 * say whether a button would do anything at all:
 *
 *   nothing is sent about something that has already passed — an appointment
 *     whose time is gone, a reminder whose day is gone (its own day still
 *     counts: a reminder due today is for today)
 *   nothing is sent where the owner can't be reached that way — no email
 *     means no email, and no Greek or Cypriot mobile number means no SMS
 *
 * Mobile numbers: Greek are 69 and eight digits more, Cypriot 9 and seven,
 * each with or without its country code (30, 357) — those are the two
 * countries VetPal is sold in (plans.txt). A landline is not a phone an SMS
 * can reach, which is why owners keep a mobile and a landline apart.
 */
final class Notifiable
{
    /** [country code, the local number that can be texted] */
    private const MOBILES = [['30', '/^69\d{8}$/'], ['357', '/^9\d{7}$/']];

    /** Whether this channel could reach the owner about something due then. */
    public static function can(string $channel, ?string $dueAt, ?string $email, ?string $phone): bool
    {
        if (self::hasPassed($dueAt)) {
            return false;
        }

        return self::reaches($channel, $email, $phone);
    }

    /**
     * Whether this channel reaches the owner at all, whatever the time: the
     * half of can() that is about the owner rather than about the clock. The
     * calendar and the dashboard send it as well (`reach_sms`, `reach_email`),
     * because the two halves are shown differently — a button for a time that
     * has gone is drawn and disabled, saying so, while a channel that can
     * never reach this owner is not drawn at all: there is no SMS icon on an
     * owner without a Greek or Cypriot mobile, and no email icon without an
     * email.
     */
    public static function reaches(string $channel, ?string $email, ?string $phone): bool
    {
        return $channel === 'sms' ? self::bySms($phone) : self::byEmail($email);
    }

    /**
     * Whether it is behind us. A date on its own (a reminder's day) counts
     * until that day is over; a date and time (an appointment) until it comes.
     */
    public static function hasPassed(?string $dueAt): bool
    {
        if ($dueAt === null || $dueAt === '') {
            return false; // nothing to be late for
        }
        $when = CarbonImmutable::parse($dueAt);

        return mb_strlen(trim($dueAt)) <= 10 ? $when->isBefore(CarbonImmutable::today()) : $when->isPast();
    }

    /** An owner with an email can be emailed. */
    public static function byEmail(?string $email): bool
    {
        return $email !== null && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /** An owner with a Greek or Cypriot mobile number can be texted. */
    public static function bySms(?string $phone): bool
    {
        // Digits only, and a dialling prefix is not part of the number: a clinic
        // writes the same mobile as 69…, +30 69…, 0030 69… or 00357 9….
        $digits = preg_replace('/^00/', '', preg_replace('/\D+/', '', (string) $phone) ?? '') ?? '';
        foreach (self::MOBILES as [$code, $local]) {
            $number = str_starts_with($digits, $code) ? substr($digits, mb_strlen($code)) : $digits;
            if (preg_match($local, $number) === 1) {
                return true;
            }
        }

        return false;
    }
}
