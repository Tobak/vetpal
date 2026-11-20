<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * One event written as iCalendar (RFC 5545), the one format every calendar
 * reads — Google, Outlook, Apple, Thunderbird — sent as an invitation
 * (`METHOD:REQUEST`) or as that invitation called off (`METHOD:CANCEL`).
 *
 * The UID is what makes the second message the **same** event rather than a
 * new one: an appointment keeps its UID for good, and every message about it
 * carries a higher SEQUENCE, so a calendar moves or removes the event it
 * already has. The sequence is the second it was written at — always higher
 * than the last one, with nothing to store.
 *
 * Times go out in UTC: a clinic's appointment is stored as its own clock time
 * (config app.timezone), and a `Z` time needs no VTIMEZONE block, which
 * Outlook otherwise insists on and Google ignores.
 */
final class CalendarInvite
{
    public const METHODS = ['REQUEST', 'CANCEL'];

    /**
     * @param  array{uid: string, method: string, start: string, end: string, summary: string,
     *     description?: string, location?: string, organizer: array{0: string, 1: string},
     *     attendee: array{0: string, 1: string}, sequence?: int}  $event  start and end as the clinic's clock
     *     time ('Y-m-d H:i:s'); organizer and attendee as [name, address]; `sequence` where two
     *     messages go in the same second and the second must still be the newer (a
     *     cancellation followed by the invitation again)
     */
    public static function write(array $event): string
    {
        $method = in_array($event['method'], self::METHODS, true) ? $event['method'] : 'REQUEST';
        $now = CarbonImmutable::now();
        [$byName, $byAddress] = $event['organizer'];
        [$toName, $toAddress] = $event['attendee'];

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//VetPal//Appointments//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:'.$method,
            'BEGIN:VEVENT',
            'UID:'.self::text($event['uid']),
            'SEQUENCE:'.($event['sequence'] ?? $now->getTimestamp()),
            'DTSTAMP:'.self::utc($now->format('Y-m-d H:i:s')),
            'DTSTART:'.self::utc($event['start']),
            'DTEND:'.self::utc($event['end']),
            'SUMMARY:'.self::text($event['summary']),
        ];
        if (($event['description'] ?? '') !== '') {
            $lines[] = 'DESCRIPTION:'.self::text($event['description']);
        }
        if (($event['location'] ?? '') !== '') {
            $lines[] = 'LOCATION:'.self::text($event['location']);
        }
        $lines[] = 'ORGANIZER;CN='.self::param($byName).':mailto:'.self::address($byAddress);
        // RSVP false: the invitation goes out from the no-reply address, so an
        // «accept» would answer nobody. The vet is told, not asked.
        $lines[] = 'ATTENDEE;CN='.self::param($toName).';ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=FALSE:mailto:'.self::address($toAddress);
        $lines[] = 'STATUS:'.($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED');
        $lines[] = 'TRANSP:OPAQUE';
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    /** The clinic's clock time as UTC, «20261125T080000Z». */
    public static function utc(string $local): string
    {
        return CarbonImmutable::parse($local, (string) config('app.timezone'))->utc()->format('Ymd\THis\Z');
    }

    /** A TEXT value: backslash, semicolon, comma and line breaks escaped (RFC 5545 §3.3.11). */
    public static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $value);
    }

    /**
     * A parameter value (CN=): quoted, since a name may hold a comma or a
     * colon, and a double quote is the one thing a quoted value cannot hold.
     */
    private static function param(string $value): string
    {
        return '"'.str_replace(['"', "\r", "\n"], ["'", ' ', ' '], $value).'"';
    }

    /** An address as a mailto: takes it — nothing that could end the line or the value. */
    private static function address(string $value): string
    {
        return preg_replace('/[\s:;,"<>]/', '', $value) ?? '';
    }

    /**
     * Lines of more than 75 octets folded: CRLF and a space, never in the
     * middle of a UTF-8 character — Greek is two bytes a letter.
     */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out[] = $current;
                $current = '';
                $limit = 74; // the leading space counts
            }
            $current .= $char;
        }
        $out[] = $current;

        return implode("\r\n ", $out);
    }
}
