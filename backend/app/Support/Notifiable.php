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
 *   nothing is sent to an email address the owner hasn't confirmed — the
 *     clinic types an address in, the owner is the one who can say it is
 *     theirs (App\Services\OwnerEmailService)
 *   nothing is sent to an owner who has said no to these messages
 *     (owners.notify, one answer for both channels — `$wants`)
 *
 * That last one is why byEmail() asks about two addresses: the one in the row
 * and the one the owner confirmed. The row keeps the address that was
 * confirmed rather than a yes/no, so the email in it counts only while it is
 * still that same address — change it and it is unconfirmed again, by itself.
 * hasEmail(), the address on its own whatever its state, is what decides
 * whether an email button is drawn at all: an owner whose address is waiting
 * to be confirmed gets the button, disabled, because it is about to become
 * something worth pressing; one with no address at all gets nothing.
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

    /**
     * Whether this channel could reach the owner about something due then.
     * $confirmedAs is the address the owner confirmed (owners.email_confirmed_as),
     * which the email channel is held to; it is asked for rather than defaulted,
     * so no caller can leave it out and quietly write to an address nobody has
     * confirmed.
     */
    public static function can(string $channel, ?string $dueAt, ?string $email, ?string $confirmedAs, ?string $phone, bool $wants): bool
    {
        if (! $wants || self::hasPassed($dueAt)) {
            return false;
        }

        return $channel === 'sms' ? self::bySms($phone) : self::byEmail($email, $confirmedAs);
    }

    /**
     * Whether this channel reaches the owner at all, whatever the time: the
     * half of can() that is about the owner rather than about the clock. The
     * calendar and the dashboard send it as well (`reach_sms`, `reach_email`),
     * because the two halves are shown differently — a button for a time that
     * has gone is drawn and disabled, saying so, while a channel that can
     * never reach this owner is not drawn at all: there is no SMS icon on an
     * owner without a Greek or Cypriot mobile, and no email icon without an
     * email. An address waiting to be confirmed is still an address: the
     * button is drawn for it, and can() is what greys it out.
     */
    public static function reaches(string $channel, ?string $email, ?string $phone): bool
    {
        return $channel === 'sms' ? self::bySms($phone) : self::hasEmail($email);
    }

    /**
     * The five answers a pair of notify buttons is drawn from, together in one
     * place: whether each channel may be pressed about this (can()), whether
     * it reaches this owner at all (reaches() — false means no button rather
     * than a dead one), and whether a disabled email button is disabled only
     * for want of the owner's confirmation, which is the one of its two
     * reasons the clinic can do something about.
     *
     * The calendar's cards, both dashboard lists and an appointment's own card
     * all send exactly these keys (shared/notify-button.ts), so a button is
     * the same thing wherever it is drawn — and asked here rather than spelt
     * out a fourth time, so the four can't drift apart.
     *
     * `opted_out` is the third reason a button is grey: the owner has said no
     * to these messages (owners.notify), which the tooltip names before either
     * of the others.
     *
     * @return array{can_sms: bool, can_email: bool, reach_sms: bool, reach_email: bool, email_unconfirmed: bool, opted_out: bool}
     */
    public static function state(?string $dueAt, ?string $email, ?string $confirmedAs, ?string $phone, bool $wants): array
    {
        return [
            'can_sms' => self::can('sms', $dueAt, $email, $confirmedAs, $phone, $wants),
            'can_email' => self::can('email', $dueAt, $email, $confirmedAs, $phone, $wants),
            'reach_sms' => self::reaches('sms', $email, $phone),
            'reach_email' => self::reaches('email', $email, $phone),
            'email_unconfirmed' => self::hasEmail($email) && ! self::byEmail($email, $confirmedAs),
            'opted_out' => ! $wants,
        ];
    }

    /**
     * Whether the owner wants appointment and reminder messages at all: what
     * owners.notify says, read off a row as the repositories select it. Only
     * an explicit «no» says no — a row older than the column, or a query that
     * did not read it, keeps what every owner had before.
     */
    public static function wants(mixed $notify): bool
    {
        return $notify !== 'no';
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

    /**
     * An owner with an email address they have confirmed can be emailed.
     * $confirmedAs is the address they confirmed: the one in the row counts
     * only while it is still that address, so changing it — in the form, by
     * an import, any way at all — stops anything going there until the new
     * one has been confirmed too. Compared as addresses are read, case aside.
     */
    public static function byEmail(?string $email, ?string $confirmedAs): bool
    {
        return self::hasEmail($email)
            && mb_strtolower(trim((string) $email)) === mb_strtolower(trim((string) $confirmedAs));
    }

    /** An address that could be written to at all, confirmed or not. */
    public static function hasEmail(?string $email): bool
    {
        return $email !== null && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /** An owner with a Greek or Cypriot mobile number can be texted. */
    public static function bySms(?string $phone): bool
    {
        return self::smsNumber($phone) !== null;
    }

    /**
     * The same mobile as the provider wants it written: digits only, with the
     * country code in front and no plus and no zeroes before it
     * (App\Services\SmsGateway, httpgreeksms.pdf §3,2) — «306973382676» for a
     * number a clinic may have typed as 6973382676, +30 697 338 2676 or
     * 0030-6973382676. Null for anything an SMS cannot reach, which is what
     * bySms() is: the rule and the way it is written are one thing, so a
     * number that passes the rule can always be addressed.
     */
    public static function smsNumber(?string $phone): ?string
    {
        // A dialling prefix is not part of the number: a clinic
        // writes the same mobile as 69…, +30 69…, 0030 69… or 00357 9….
        $digits = preg_replace('/^00/', '', preg_replace('/\D+/', '', (string) $phone) ?? '') ?? '';
        foreach (self::MOBILES as [$code, $local]) {
            $number = str_starts_with($digits, $code) ? substr($digits, mb_strlen($code)) : $digits;
            if (preg_match($local, $number) === 1) {
                return $code.$number;
            }
        }

        return null;
    }
}
