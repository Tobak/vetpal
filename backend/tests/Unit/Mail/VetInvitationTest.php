<?php

namespace Tests\Unit\Mail;

use App\Mail\VetInvitation;
use Tests\TestCase;

/**
 * What the vet's invitation says — the first one, an update, a cancellation,
 * each with the appointment in full — and the attachment that makes it one:
 * `text/calendar` with the method in its type.
 */
class VetInvitationTest extends TestCase
{
    private function row(array $overrides = []): object
    {
        return (object) ($overrides + ['appointment_id' => 'A001', 'patient' => 'Λούνα', 'owner' => 'Μαρία Παπαδοπούλου',
            'vet' => 'Γιώργος Νικολάου', 'vet_email' => 'giorgos@example.com', 'start_time' => '2026-11-25 11:00:00',
            'end_time' => '2026-11-25 11:30:00', 'reason' => 'Εμβόλιο', 'room' => 'Αίθουσα 1', 'address' => 'Πατησίων 10, Αθήνα']);
    }

    public function test_an_invitation_names_the_pet_the_owner_the_day_and_the_clinic(): void
    {
        app()->setLocale('el');
        $words = (new VetInvitation($this->row(), 'Κτηνιατρείο Αθηνών', 'ICS'))->words();

        $this->assertSame('Ραντεβού για Λούνα στις 25 Νοεμβρίου 2026, ώρα 11:00', $words['subject']);
        $this->assertStringContainsString('Μαρία Παπαδοπούλου', $words['lines'][0]);
        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0]);
        $this->assertStringContainsString('Γιώργος Νικολάου', $words['greeting']);
    }

    /** Everything the appointment holds, one line each, in the language being written. */
    public function test_the_details_are_the_whole_appointment(): void
    {
        app()->setLocale('en');
        $this->assertSame([
            'Date: November 25, 2026',
            'Time: 11:00–11:30',
            'Patient: Λούνα',
            'Owner: Μαρία Παπαδοπούλου',
            'Reason: Εμβόλιο',
            'Vet: Γιώργος Νικολάου',
            'Room: Αίθουσα 1',
            'Address: Clinic, Πατησίων 10, Αθήνα',
        ], VetInvitation::details($this->row(), 'Clinic'));

        // What it hasn't got is left out rather than left empty.
        $bare = VetInvitation::details($this->row(['reason' => '', 'room' => null, 'owner' => null, 'address' => '', 'end_time' => null]), 'Clinic');
        $this->assertSame(['Date: November 25, 2026', 'Time: 11:00', 'Patient: Λούνα', 'Vet: Γιώργος Νικολάου'], $bare);
    }

    /** Sent again after a change: an update, saying so, with the details as they are now. */
    public function test_an_update_says_it_has_changed(): void
    {
        app()->setLocale('en');
        $words = (new VetInvitation($this->row(['start_time' => '2026-11-26 09:15:00', 'end_time' => null]), 'Clinic', 'ICS', updated: true))->words();

        $this->assertSame('Updated: appointment for Λούνα on November 26, 2026 at 09:15', $words['subject']);
        $this->assertStringContainsString('has changed', $words['lines'][0]);
        $this->assertContains('Time: 09:15', $words['details']);
        $this->assertStringContainsString('move it in your calendar', $words['after']);
    }

    public function test_a_cancellation_says_so(): void
    {
        app()->setLocale('en');
        $words = (new VetInvitation($this->row(), 'Clinic', 'ICS', true))->words();

        $this->assertStringStartsWith('Cancelled:', $words['subject']);
        $this->assertStringContainsString('has been cancelled', $words['lines'][0]);
        $this->assertStringContainsString('take it off your calendar', $words['after']);
    }

    public function test_the_event_is_attached_as_a_calendar_with_its_method(): void
    {
        $invite = (new VetInvitation($this->row(), 'Clinic', "BEGIN:VCALENDAR\r\n"))->attachments()[0];
        $this->assertSame('text/calendar; method=REQUEST; charset=UTF-8', $invite->mime);
        $this->assertSame('invite.ics', $invite->as);

        $cancel = (new VetInvitation($this->row(), 'Clinic', 'ICS', true))->attachments()[0];
        $this->assertSame('text/calendar; method=CANCEL; charset=UTF-8', $cancel->mime);
    }
}
