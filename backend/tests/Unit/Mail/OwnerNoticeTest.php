<?php

namespace Tests\Unit\Mail;

use App\Mail\OwnerNotice;
use Tests\TestCase;

/**
 * What the owner's email says, without sending or rendering anything: the
 * subject and the paragraphs, in the language it is being sent in, with the
 * clinic's own data (the pet, the reminder's title) left as it is.
 */
class OwnerNoticeTest extends TestCase
{
    private function row(string $due, string $detail = 'Εμβόλιο λύσσας'): object
    {
        return (object) ['owner' => 'Μαρία Παπαδοπούλου', 'patient' => 'Λούνα',
            'detail' => $detail, 'due_at' => $due, 'owner_email' => 'maria@example.com'];
    }

    private function words(string $kind, object $row, string $locale = 'el'): array
    {
        app()->setLocale($locale);

        return (new OwnerNotice($kind, $row, 'Κτηνιατρείο Αθηνών'))->words();
    }

    /** An appointment: the pet, the clinic, the day and the hour, and the reason when there is one. */
    public function test_an_appointment_names_the_pet_the_day_and_the_hour(): void
    {
        $words = $this->words('appointment', $this->row('2026-11-02 11:00:00'));
        $this->assertSame('Ραντεβού για Λούνα στις 2 Νοεμβρίου 2026', $words['subject']);
        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0]);
        $this->assertStringContainsString('11:00', $words['lines'][0]);
        $this->assertSame('Αιτία: Εμβόλιο λύσσας', $words['lines'][1]);
        $this->assertStringContainsString('Μαρία Παπαδοπούλου', $words['greeting']);

        // No reason: that paragraph is left out rather than left empty.
        $plain = $this->words('appointment', $this->row('2026-11-02 11:00:00', ''));
        $this->assertCount(2, $plain['lines']);
        $this->assertSame([], array_filter($plain['lines'], fn (string $l) => trim($l) === ''));
    }

    /** A reminder is due on a day, not at an hour, and is called by its own title. */
    public function test_a_reminder_is_due_on_a_day(): void
    {
        $words = $this->words('notification', $this->row('2026-11-10'));
        $this->assertSame('Υπενθύμιση για Λούνα: Εμβόλιο λύσσας', $words['subject']);
        $this->assertStringContainsString('10 Νοεμβρίου 2026', $words['lines'][0]);
        $this->assertStringNotContainsString('00:00', $words['lines'][0]);

        // Without a title it is still a message about the pet, not about nothing.
        $untitled = $this->words('notification', $this->row('2026-11-10', ''));
        $this->assertSame('Υπενθύμιση για Λούνα', $untitled['subject']);
        $this->assertStringContainsString('Λούνα', $untitled['lines'][0]);
    }

    /** Called off: what was cancelled, and what to do about it. */
    public function test_a_cancelled_appointment_says_which_one(): void
    {
        $words = $this->words('called_off', $this->row('2026-11-02 11:00:00'));
        $this->assertStringContainsString('Ακύρωση', $words['subject']);
        $this->assertStringContainsString('ακυρώθηκε', $words['lines'][0]);
        $this->assertStringContainsString('11:00', $words['lines'][0]);
    }

    /** Each language writes the date its own way; the pet and the clinic are never translated. */
    public function test_every_language_writes_its_own_date(): void
    {
        $dates = [
            'en' => 'November 2, 2026',
            'el' => '2 Νοεμβρίου 2026',
            'es' => '2 de noviembre de 2026',
            'it' => '2 novembre 2026',
        ];
        foreach ($dates as $locale => $written) {
            $words = $this->words('appointment', $this->row('2026-11-02 11:00:00'), $locale);
            $this->assertStringContainsString($written, $words['subject'], $locale);
            $this->assertStringContainsString('Λούνα', $words['subject'], $locale);
            $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0], $locale);
        }
    }

    /** A row without a date is not dated by guesswork: the day is simply left out. */
    public function test_anything_that_is_not_a_date_leaves_the_day_blank(): void
    {
        foreach (['', 'tomorrow-ish'] as $due) {
            $words = $this->words('appointment', $this->row($due));
            $this->assertStringContainsString('Λούνα', $words['subject']);
            $this->assertStringNotContainsString('2026', $words['subject']);
        }
    }
}
