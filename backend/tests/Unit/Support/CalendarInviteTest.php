<?php

namespace Tests\Unit\Support;

use App\Support\CalendarInvite;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * The iCalendar text itself: what every calendar has to be able to read —
 * CRLF lines, folded at 75 octets without splitting a Greek letter, UTC
 * times, escaped text — and the two methods.
 */
class CalendarInviteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Europe/Athens']);
        Carbon::setTestNow('2026-11-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function event(array $overrides = []): string
    {
        return CalendarInvite::write($overrides + [
            'uid' => 'appointment-7-A001@vetpal.net', 'method' => 'REQUEST',
            'start' => '2026-11-25 11:00:00', 'end' => '2026-11-25 11:30:00',
            'summary' => 'Λούνα — Εμβόλιο', 'description' => "Ιδιοκτήτης: Μαρία\nΑιτία: Εμβόλιο",
            'location' => 'Κτηνιατρείο, Αθήνα', 'organizer' => ['Κτηνιατρείο', 'noreply@vetpal.net'],
            'attendee' => ['Γιώργος', 'giorgos@example.com'],
        ]);
    }

    /** Unfolded again, as a calendar reads it. */
    private function unfold(string $ics): string
    {
        return str_replace("\r\n ", '', $ics);
    }

    public function test_an_invitation_is_a_request_for_one_event_in_utc(): void
    {
        $ics = $this->unfold($this->event());
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("METHOD:REQUEST\r\n", $ics);
        $this->assertStringContainsString("UID:appointment-7-A001@vetpal.net\r\n", $ics);
        // Athens is UTC+2 in November: 11:00 there is 09:00Z.
        $this->assertStringContainsString("DTSTART:20261125T090000Z\r\n", $ics);
        $this->assertStringContainsString("DTEND:20261125T093000Z\r\n", $ics);
        $this->assertStringContainsString("STATUS:CONFIRMED\r\n", $ics);
        $this->assertStringContainsString('ORGANIZER;CN="Κτηνιατρείο":mailto:noreply@vetpal.net', $ics);
        $this->assertStringContainsString('ATTENDEE;CN="Γιώργος";', $ics);
        $this->assertStringContainsString(':mailto:giorgos@example.com', $ics);
        // The second it was written: higher every time it is sent again.
        $this->assertStringContainsString('SEQUENCE:'.Carbon::now()->getTimestamp(), $ics);
    }

    /** Two messages in one second: the caller says which is the newer. */
    public function test_a_sequence_can_be_given(): void
    {
        $this->assertStringContainsString("SEQUENCE:42\r\n", $this->event(['sequence' => 42]));
    }

    public function test_a_cancellation_is_the_same_event_cancelled(): void
    {
        $ics = $this->unfold($this->event(['method' => 'CANCEL']));
        $this->assertStringContainsString("METHOD:CANCEL\r\n", $ics);
        $this->assertStringContainsString("STATUS:CANCELLED\r\n", $ics);
        $this->assertStringContainsString("UID:appointment-7-A001@vetpal.net\r\n", $ics);
    }

    public function test_text_is_escaped_and_lines_end_in_crlf(): void
    {
        $ics = $this->unfold($this->event(['summary' => 'a, b; c\\d']));
        $this->assertStringContainsString('SUMMARY:a\, b\; c\\\\d', $ics);
        $this->assertStringContainsString('DESCRIPTION:Ιδιοκτήτης: Μαρία\nΑιτία: Εμβόλιο', $ics);
        $this->assertSame(0, preg_match("/(?<!\r)\n/", $ics), 'a bare LF');
    }

    /** No line is longer than 75 octets, and a fold never splits a two-byte letter. */
    public function test_long_lines_are_folded_on_character_boundaries(): void
    {
        $long = str_repeat('Λούνα ', 40);
        $ics = $this->event(['summary' => $long]);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), $line);
        }
        $this->assertStringContainsString('SUMMARY:'.CalendarInvite::text($long), $this->unfold($ics));
    }

    /** A name or an address can't end the line or the value it is in. */
    public function test_names_and_addresses_cannot_break_out(): void
    {
        $ics = $this->unfold($this->event(['attendee' => ["Γιώργος \"Doc\"\r\nX-EVIL:1", "giorgos@example.com\r\nX-EVIL:2"]]));
        $this->assertStringNotContainsString("\r\nX-EVIL", $ics);
    }
}
