<?php

namespace Tests\Unit\Mail;

use App\Mail\AppointmentRequested;
use App\Support\Registry;
use Tests\TestCase;

/**
 * What the practice is told when one of its clients asks for an appointment.
 *
 * The one message VetPal sends to a **clinic** about its own records, so it
 * is in the clinic's language, sent in VetPal's name and not the clinic's,
 * and carries the owner's own words unchanged. What it must never carry is
 * an hour: there is none, and a reader who found one would go looking for an
 * appointment that does not exist.
 */
class AppointmentRequestedTest extends TestCase
{
    private function mail(string $part = 'morning', string $urgency = 'asap', ?string $second = null,
        string $reason = 'Εμβόλιο'): AppointmentRequested
    {
        return new AppointmentRequested(clinic: 'Κτηνιατρείο Αθηνών', address: 'vet@example.com', pet: 'Λούνα',
            preferred: '2026-11-24', second: $second, partOfDay: $part, urgency: $urgency, reason: $reason);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    public function test_it_names_the_pet_the_day_the_part_and_how_soon(): void
    {
        $words = $this->mail()->words();

        $this->assertSame('Λούνα — an appointment has been asked for', $words['heading']);
        $this->assertSame([
            'Day asked for: 2026-11-24',
            'Part of the day: Morning (08:00–12:00)',
            'How soon: As soon as possible',
        ], $words['lines']);
        $this->assertSame('Εμβόλιο', $words['reason']);
    }

    public function test_a_second_choice_is_a_line_of_its_own_and_only_when_there_is_one(): void
    {
        $this->assertContains('Or: 2026-11-26', $this->mail(second: '2026-11-26')->words()['lines']);
        $this->assertNotContains('Or: ', $this->mail()->words()['lines']);
    }

    /**
     * The words come off the Registry's own options, so the message and the
     * clinic's own form can never name a part of the day differently.
     */
    public function test_every_option_is_named_as_the_registry_names_it(): void
    {
        foreach (Registry::get('appointment_requests')['fields']['part_of_day']['options'] as $code => $label) {
            $this->assertContains("Part of the day: $label", $this->mail(part: $code)->words()['lines']);
        }
        foreach (Registry::get('appointment_requests')['fields']['urgency']['options'] as $code => $label) {
            $this->assertContains("How soon: $label", $this->mail(urgency: $code)->words()['lines']);
        }
    }

    /** An option nobody wrote falls back rather than printing a bare code. */
    public function test_an_unknown_option_falls_back_to_the_first(): void
    {
        $this->assertContains('Part of the day: Morning (08:00–12:00)', $this->mail(part: 'at dawn')->words()['lines']);
    }

    /**
     * The whole point of the shape, said in the message itself: no hour was
     * chosen and the clinic books the time.
     */
    public function test_it_says_outright_that_no_hour_was_chosen(): void
    {
        $this->assertStringContainsString('chose no hour', $this->mail()->words()['footer']);
    }

    public function test_the_subject_names_the_pet(): void
    {
        $this->assertStringContainsString('Appointment request: Λούνα', $this->mail()->envelope()->subject);
    }

    /** Nothing is added where the owner wrote nothing. */
    public function test_an_empty_reason_is_simply_absent(): void
    {
        $this->assertSame('', $this->mail(reason: '')->words()['reason']);
    }
}
