<?php

namespace Tests\Unit\Support;

use App\Support\SmsText;
use Tests\TestCase;

/**
 * What an owner is told by SMS, and in what letters: the three messages, the
 * provider's own alphabet and the length that is the money — anything over
 * one message costs the clinic two and is paid for as one.
 */
class SmsTextTest extends TestCase
{
    /** A row as App\Repositories\NotifyRepository reads one. */
    private function row(string $due, string $patient = 'Λούνα', string $detail = ''): object
    {
        return (object) ['patient' => $patient, 'detail' => $detail, 'due_at' => $due];
    }

    public function test_an_appointment_names_the_clinic_the_pet_the_day_and_the_hour(): void
    {
        $text = SmsText::of('appointment', $this->row('2026-11-02 11:00:00', detail: 'Εμβόλιο'),
            'Κτηνιατρείο Αθηνών', 'el');

        $this->assertSame('Κτηνιατρείο Αθηνών: ραντεβού για Λούνα στις 02/11/2026, 11:00. Αιτία: Εμβόλιο', $text);
    }

    /** A reminder is due on a day and has no hour, so none is written. */
    public function test_a_reminder_is_a_day_and_what_it_is_for(): void
    {
        $with = SmsText::of('notification', $this->row('2026-11-10', detail: 'Αντιλυσσικό'), 'Vet Athens', 'el');
        $this->assertSame('Vet Athens: για Λούνα προγραμματίζεται Αντιλυσσικό στις 10/11/2026.', $with);

        $without = SmsText::of('notification', $this->row('2026-11-10'), 'Vet Athens', 'el');
        $this->assertSame('Vet Athens: για Λούνα προγραμματίζεται επίσκεψη στις 10/11/2026.', $without);
    }

    public function test_a_cancelled_appointment_says_so(): void
    {
        $this->assertSame('Vet Athens: το ραντεβού για Λούνα στις 02/11/2026, 11:00 ακυρώθηκε.',
            SmsText::of('called_off', $this->row('2026-11-02 11:00:00'), 'Vet Athens', 'el'));
    }

    /** The clinic reads VetPal in its own language, and so do its owners. */
    public function test_it_is_written_in_the_clinics_language(): void
    {
        $row = $this->row('2026-11-02 11:00:00');
        $this->assertSame('Vet Athens: appointment for Λούνα on 11/02/2026 at 11:00.',
            SmsText::of('appointment', $row, 'Vet Athens', 'en'));
        $this->assertSame('Vet Athens: cita para Λούνα el 02/11/2026 a las 11:00.',
            SmsText::of('appointment', $row, 'Vet Athens', 'es'));
        $this->assertSame('Vet Athens: appuntamento per Λούνα il 02/11/2026 alle 11:00.',
            SmsText::of('appointment', $row, 'Vet Athens', 'it'));
    }

    /**
     * One message is what the clinic is charged for, so one message is what
     * is sent: the clinic's name gives way first, and the reason is said only
     * while all of it fits.
     */
    public function test_nothing_comes_out_longer_than_one_message(): void
    {
        $long = str_repeat('Κτηνιατρικό Κέντρο ', 12);
        $text = SmsText::of('appointment', $this->row('2026-11-02 11:00:00', detail: 'Ετήσιος εμβολιασμός'), $long, 'el');

        $this->assertLessThanOrEqual(SmsText::ONE_MESSAGE, SmsText::units($text));
        $this->assertStringContainsString('02/11/2026, 11:00', $text);
        // There was no room for it, so it is left out rather than cut in half.
        $this->assertStringNotContainsString('Αιτία', $text);

        // A reason that does fit is there in full.
        $short = SmsText::of('appointment', $this->row('2026-11-02 11:00:00', detail: 'Εμβόλιο'), 'Vet', 'el');
        $this->assertStringEndsWith('Αιτία: Εμβόλιο', $short);
    }

    /** What the provider counts twice, counted twice (httpgreeksms.pdf §5,1). */
    public function test_eight_characters_count_as_two(): void
    {
        $this->assertSame(5, SmsText::units('Λούνα'));
        $this->assertSame(2, SmsText::units('€'));
        $this->assertSame(16, SmsText::units('[]^{}|~€')); // eight of them, two each
        $this->assertSame(0, SmsText::units(''));
    }

    /**
     * The provider carries no accent but the Greek tonos, so the four
     * languages' own letters are written plainly rather than arriving as
     * question marks — or having the message refused outright.
     */
    public function test_letters_the_provider_does_not_carry_are_written_plainly(): void
    {
        $this->assertSame('Clinica Veterinaria Munoz', SmsText::plain('Clínica Veterinaria Muñoz'));
        $this->assertSame('Perche no', SmsText::plain('Perché no'));
        $this->assertSame('προιόν', SmsText::plain('προϊόν')); // the diaeresis goes, the tonos stays
        $this->assertSame('Λούνα', SmsText::plain('Λούνα')); // the tonos it does carry
        $this->assertSame("'quoted' - and...", SmsText::plain('‘quoted’ — and…'));

        // Anything still outside its list goes, and leaves no gap behind it.
        $this->assertSame('Vet Clinic', SmsText::plain("Vet \u{1f436} Clinic"));
        $this->assertSame('one two', SmsText::plain("one \t\n  two "));
    }

    public function test_it_is_cut_at_a_space_rather_than_inside_a_word(): void
    {
        $this->assertSame('Vet Athens', SmsText::fit('Vet Athens clinic', 14));
        $this->assertSame('', SmsText::fit('Vet Athens', 0));
        $this->assertSame('Vet Athens', SmsText::fit('Vet Athens', 160));
        // A single long word has nowhere to be cut, so it is cut where the budget ends.
        $this->assertSame('Κτηνιατρει', SmsText::fit('Κτηνιατρειο', 10));
        // And the double characters are paid for as it goes: two of them, not four.
        $this->assertSame('ab', SmsText::fit('ab€€', 3));
    }

    /** The charset the provider reads, which is what its own documentation asks for. */
    public function test_the_text_goes_out_in_the_providers_charset(): void
    {
        $iso = SmsText::bytes('Λούνα', 'ISO-8859-7');
        $this->assertSame('Λούνα', mb_convert_encoding($iso, 'UTF-8', 'ISO-8859-7'));
        $this->assertSame(5, strlen($iso)); // one byte a letter, where UTF-8 takes two

        $this->assertSame('Λούνα', SmsText::bytes('Λούνα', 'UTF-8'));
    }

    /** A message is never dated by accident: no date at all is simply no date. */
    public function test_a_row_without_a_date_says_nothing_about_one(): void
    {
        foreach ([null, '', 'όχι ημερομηνία'] as $due) {
            $text = SmsText::of('appointment', (object) ['patient' => 'Λούνα', 'detail' => '', 'due_at' => $due], 'Vet', 'en');
            $this->assertStringNotContainsString(date('Y'), $text, var_export($due, true));
        }
    }
}
