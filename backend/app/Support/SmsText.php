<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * What an animal's owner is told by SMS, and in what letters.
 *
 * Two things, together here because both are the text of one message and
 * neither can be decided without the other: the words
 * (App\Mail\OwnerNotice holds the same three messages' email wording, which
 * is a page and not a line), and the alphabet the provider carries — one
 * being cut to fit the other.
 *
 * It says the same three things the email does: that the pet has an
 * appointment, that something it is due for has come round, and that an
 * appointment is off (App\Services\NotifyService). What it does not say is
 * everything the length cannot pay for:
 *
 *   the clinic's name comes **first**, because the sender field is VetPal's
 *     and not the clinic's (config/sms.php) — so the first thing an owner
 *     reads is who is writing to them
 *   there is no greeting, no signature and no "ring us if that doesn't
 *     suit": an owner with the clinic's name and a date in their hand knows
 *     how to ring, and those words cost a second message
 *   the reason for the appointment is said only while it fits
 *
 * It is cut to ONE_MESSAGE, which is the money: the provider charges two
 * messages for anything over it, while VetPal takes exactly one off what the
 * clinic has bought (App\Services\SmsService). A long clinic name is
 * therefore shortened before anything else is dropped, and nothing here can
 * come out longer.
 *
 * The letters are the provider's own list (httpgreeksms.pdf §5,2): Latin
 * letters, the Greek alphabet with or without its tonos, the digits and a
 * short list of punctuation. It carries no Latin accent and no Greek
 * diaeresis, so «Clínica», «perché» and «προϊόν» are written through
 * SIMPLER before anything is measured — a letter it has never heard of is
 * not a question mark in an owner's pocket, and the provider refuses a
 * message it cannot encode outright.
 */
final class SmsText
{
    /** What one message holds, and what every message of ours is cut to. */
    public const ONE_MESSAGE = 160;

    /** The longest the provider takes at all (two messages' worth; §5). */
    public const MAX = 306;

    /** Characters the provider counts as two of them (§5,1). */
    private const DOUBLE = ['[', ']', '^', '{', '}', '|', '~', '€'];

    /**
     * What a letter it does not carry is written as. The accents of the four
     * languages VetPal is read in, and the Greek diaeresis — none of them is
     * in the provider's list, while the plain letter under each is.
     */
    private const SIMPLER = [
        'ΐ' => 'ι', 'ΰ' => 'υ', 'ϊ' => 'ι', 'ϋ' => 'υ', 'Ϊ' => 'Ι', 'Ϋ' => 'Υ',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ñ' => 'n', 'ç' => 'c', 'ý' => 'y', 'ÿ' => 'y',
        'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A', 'Å' => 'A',
        'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
        'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'Ñ' => 'N', 'Ç' => 'C', 'Ý' => 'Y',
        'ß' => 'ss', 'æ' => 'ae', 'Æ' => 'AE', 'ø' => 'o', 'Ø' => 'O',
        // What a keyboard, a paste from a word processor or a copied email leaves behind.
        '‘' => "'", '’' => "'", '‚' => "'", '“' => '"', '”' => '"', '„' => '"',
        '–' => '-', '—' => '-', '−' => '-', '…' => '...', '·' => '.',
        "\u{00a0}" => ' ', "\u{202f}" => ' ', '«' => '"', '»' => '"',
    ];

    /** Everything the provider carries (§5,2), as one class for the filter. */
    private const KEEPS = '/[^A-Za-z0-9α-ωςΑ-Ωάέήίόύώ'
        .'ΆΈΉΊΌΎΏ !@#$%^&*()_\-+=\{\}\[\]|:;\'<>,.?\/~€\n]+/u';

    /**
     * The whole of one message, in $locale and no longer than one message.
     *
     * $kind is what it is about — App\Repositories\NotifyRepository::ABOUT's
     * own keys, or 'called_off' for an appointment that is off, exactly as
     * App\Mail\OwnerNotice takes them. $row is the record as that repository
     * reads it (patient, detail, due_at) and $clinic the clinic's own name.
     */
    public static function of(string $kind, object $row, string $clinic, string $locale): string
    {
        $patient = self::plain((string) ($row->patient ?? ''));
        $detail = self::plain(trim((string) ($row->detail ?? '')));
        $name = self::plain(trim($clinic));
        $due = self::due($row);
        $of = fn (string $clinic) => [
            'clinic' => $clinic, 'patient' => $patient, 'title' => $detail,
            'date' => $due?->locale($locale)->isoFormat('L') ?? '',
            'time' => $kind === 'notification' ? '' : $due?->format('H:i') ?? '',
        ];
        $line = fn (string $clinic) => self::plain(match ($kind) {
            'notification' => $detail === ''
                ? __(':clinic: :patient is due for a visit on :date.', $of($clinic), $locale)
                : __(':clinic: :patient is due for :title on :date.', $of($clinic), $locale),
            'called_off' => __(':clinic: the appointment for :patient on :date at :time is cancelled.', $of($clinic), $locale),
            default => __(':clinic: appointment for :patient on :date at :time.', $of($clinic), $locale),
        });

        // The clinic's name is the one part of it that is neither a date nor the
        // animal, so it is what gives way first: a practice with a long name is
        // shortened rather than having the hour cut off the end of the message.
        $text = $line($name);
        $over = self::units($text) - self::ONE_MESSAGE;
        if ($over > 0) {
            $text = $line(self::fit($name, self::units($name) - $over));
        }
        $text = self::fit($text, self::ONE_MESSAGE);

        // And the reason for the appointment only while there is room for all of it.
        if ($kind === 'appointment' && $detail !== '') {
            $reason = $text.' '.self::plain(__('Reason: :reason', ['reason' => $detail], $locale));
            if (self::units($reason) <= self::ONE_MESSAGE) {
                $text = $reason;
            }
        }

        return $text;
    }

    /**
     * How many of the provider's characters a text comes to: its own length,
     * with the eight it counts twice counted twice (§5,1). This is what the
     * provider charges by, so it is what everything here is measured in.
     */
    public static function units(string $text): int
    {
        $doubles = 0;
        foreach (self::DOUBLE as $char) {
            $doubles += mb_substr_count($text, $char);
        }

        return mb_strlen($text) + $doubles;
    }

    /**
     * The same text in letters the provider carries: the accents written
     * plainly (SIMPLER) and anything still outside its list dropped — not
     * replaced by a mark, which would read as damage rather than as a word.
     * Runs of blank space become one space, so a dropped letter leaves no gap.
     */
    public static function plain(string $text): string
    {
        $text = strtr($text, self::SIMPLER);
        $text = (string) preg_replace(self::KEEPS, '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * $text cut to $units of the provider's characters, at a space where
     * there is one to cut at — a message is never allowed to end in the
     * middle of a word for want of two characters. Nothing is added to say it
     * was cut: an ellipsis is three characters of the owner's message spent
     * saying nothing.
     */
    public static function fit(string $text, int $units): string
    {
        if ($units <= 0) {
            return '';
        }
        if (self::units($text) <= $units) {
            return $text;
        }
        // The eight double characters make this an inch at a time rather than a
        // substr: a cut by length could still come out over the budget.
        $out = '';
        foreach (mb_str_split($text) as $char) {
            if (self::units($out.$char) > $units) {
                break;
            }
            $out .= $char;
        }
        $space = mb_strrpos($out, ' ');

        return rtrim($space !== false && $space >= $units - 20 ? mb_substr($out, 0, $space) : $out);
    }

    /**
     * The text as it goes on the wire, in the charset the provider reads
     * (config/sms.php — UTF-8 today, whatever its 2010 manual says).
     * Anything a narrower charset could not hold has already been written
     * plainly by plain(), so nothing is lost by converting to one.
     */
    public static function bytes(string $text, string $charset): string
    {
        if (mb_strtoupper($charset) === 'UTF-8') {
            return $text;
        }

        return (string) mb_convert_encoding($text, $charset, 'UTF-8');
    }

    /** When it is due, or null for anything that is not a date: a message is never dated by accident. */
    private static function due(object $row): ?CarbonImmutable
    {
        $at = $row->due_at ?? null;

        try {
            return is_string($at) && $at !== '' ? CarbonImmutable::parse($at) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
