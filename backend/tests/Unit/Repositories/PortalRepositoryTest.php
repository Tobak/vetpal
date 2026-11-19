<?php

namespace Tests\Unit\Repositories;

use App\Repositories\PortalRepository;
use App\Support\PortalOwner;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The portal's queries, as prepared: the one place in VetPal that reads
 * across clinics, so what is checked here is that every query is narrowed to
 * the reader's own (clinic, owner) pairs — **both** halves, every time — and
 * that nothing of theirs travels as anything but a binding.
 */
class PortalRepositoryTest extends TestCase
{
    use CapturesQueries;

    private PortalRepository $portal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->portal = new PortalRepository;
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', [
            (object) ['user_id' => 1, 'owner_id' => 'O001', 'clinic' => 'A', 'clinic_email' => 'a@example.com'],
            (object) ['user_id' => 7, 'owner_id' => 'O004', 'clinic' => 'B', 'clinic_email' => 'b@example.com'],
        ]);
    }

    private function nobody(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', []);
    }

    public function test_the_address_finds_the_clinics_and_travels_as_a_binding(): void
    {
        $queries = $this->captureQueries(fn () => $this->portal->ownersByEmail('maria@example.com'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `owners` as `o`', $sql);
        $this->assertStringContainsString('inner join `users` as `u` on `u`.`id` = `o`.`user_id`', $sql);
        $this->assertStringContainsString('`o`.`email` = ?', $sql);
        // What the portal shows: only a clinic that is open.
        $this->assertStringContainsString('`u`.`active` = ?', $sql);
        $this->assertStringContainsString('`u`.`ends_at` is null', $sql);
        $this->assertContains('maria@example.com', $this->bindingsOf($queries));
        // Each practice by the name it calls itself, the account's where it
        // has not said [330] — and ordered by the same name, so the list is
        // alphabetical by what the reader is shown.
        $this->assertStringContainsString("coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`) as `clinic`", $sql);
        $this->assertStringContainsString("order by coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`)", $sql);
    }

    public function test_every_clinic_counts_when_asking_whether_anybody_lists_the_address(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->ownersByEmail('maria@example.com', openOnly: false)));

        $this->assertStringNotContainsString('`u`.`active`', $sql);
        $this->assertStringNotContainsString('`ends_at`', $sql);
    }

    /**
     * Each read, narrowed to the pairs: the clinic and the owner together. A
     * clinic alone would hand over another client's records, and an owner code
     * alone another practice's — codes repeat between them.
     */
    public function test_every_read_is_narrowed_to_the_clinic_and_the_owner(): void
    {
        foreach ($this->reads() as $what => $read) {
            $queries = $this->captureQueries($read);
            $sql = $this->sqlOf($queries);
            $bindings = $this->bindingsOf($queries);

            $this->assertStringContainsString('`user_id` = ?', $sql, "$what: narrowed by clinic");
            $this->assertStringContainsString('`owner_id` = ?', $sql, "$what: narrowed by owner");
            $this->assertContains(1, $bindings, "$what: the clinic");
            $this->assertContains('O001', $bindings, "$what: the owner there");
        }
    }

    /** A read across their practices carries every pair; one about a single record, that pair alone. */
    public function test_a_read_across_their_practices_carries_every_pair(): void
    {
        foreach (['pets', 'appointments ahead', 'reminders', 'visits', 'shared files', 'one shared file', 'prescriptions'] as $what) {
            $bindings = $this->bindingsOf($this->captureQueries($this->reads()[$what]));

            $this->assertContains(7, $bindings, "$what: the second clinic");
            $this->assertContains('O004', $bindings, "$what: the owner there");
        }
    }

    /** A table hanging off a patient is narrowed through the join to patients, on both halves of the link. */
    public function test_an_animals_species_is_read_in_the_readers_language(): void
    {
        // [294] (the NamesSpecies concern): the English name where there is
        // one, the stored name where there is not — and the tests read English.
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->pets($this->who())));

        $this->assertStringContainsString("coalesce(nullif(`s`.`name_en`, ''), `s`.`name`) as `species`", $sql);
        $this->assertStringContainsString("coalesce(nullif(`b`.`name_en`, ''), `b`.`name`) as `breed`", $sql);
    }

    public function test_a_pets_records_are_reached_through_the_patient(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->visits($this->who(), 'P001', 50)));

        $this->assertStringContainsString('inner join `patients` as `p` on `p`.`patient_id` = `h`.`patient_id` and `p`.`user_id` = `h`.`user_id`', $sql);
        $this->assertStringContainsString('`h`.`patient_id` = ?', $sql);
        $this->assertStringContainsString('`p`.`owner_id` = ?', $sql);
    }

    /**
     * No pairs matches nothing, rather than everything: an empty nested where()
     * would add no SQL at all and hand the asker every clinic's records.
     */
    public function test_a_reader_no_clinic_lists_matches_nothing(): void
    {
        foreach (['pets' => fn () => $this->portal->pets($this->nobody()),
            'visits' => fn () => $this->portal->visits($this->nobody(), null, 50),
            'files' => fn () => $this->portal->sharedFiles($this->nobody(), null, 50),
            'file' => fn () => $this->portal->findSharedFile($this->nobody(), 3),
            'prescriptions' => fn () => $this->portal->prescriptions($this->nobody(), null, 50),
            'stays' => fn () => $this->portal->stays($this->nobody(), null, 50),
            'current stays' => fn () => $this->portal->currentStays($this->nobody(), null, 50),
            'medications' => fn () => $this->portal->medications($this->nobody(), null, 50),
            'letterhead' => fn () => $this->portal->letterhead($this->nobody(), 1)] as $what => $read) {
            $queries = $this->captureQueries($read);
            $this->assertStringContainsString('`user_id` = ?', $this->sqlOf($queries), $what);
            $this->assertContains(-1, $this->bindingsOf($queries), "$what: an id no row can have");
        }
    }

    public function test_a_cancelled_appointment_and_an_unshared_file_are_left_out(): void
    {
        $appointments = $this->sqlOf($this->captureQueries(fn () => $this->portal->appointments($this->who(), null, true, 20)));
        $this->assertStringContainsString('`x`.`status` != ?', $appointments);
        $this->assertStringContainsString('`x`.`start_time` >= ?', $appointments);
        // The room is never read: an owner is told a pet, a day and an hour.
        $this->assertStringNotContainsString('room', $appointments);

        $files = $this->sqlOf($this->captureQueries(fn () => $this->portal->sharedFiles($this->who(), null, 20)));
        $this->assertStringContainsString('`a`.`shared_at` is not null', $files);
        $this->assertStringContainsString('`a`.`kind` != ?', $files);
    }

    /**
     * A prescription's medicines are asked for by the (clinic, prescription)
     * keys of rows already read, so both halves are in the query here too —
     * and no keys means no query at all rather than a query matching anything.
     */
    public function test_the_medicines_are_asked_for_by_clinic_and_prescription(): void
    {
        $queries = $this->captureQueries(fn () => $this->portal->prescriptionItems([
            ['user_id' => 1, 'prescription_id' => 'Q001'],
            ['user_id' => 7, 'prescription_id' => 'Q009'],
        ], 50));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `prescription_items` as `i`', $sql);
        $this->assertStringContainsString('(`i`.`user_id` = ? and `i`.`prescription_id` = ?) or (`i`.`user_id` = ? and `i`.`prescription_id` = ?)', $sql);
        $this->assertSame([1, 'Q001', 7, 'Q009'], $this->bindingsOf($queries));
        // The clinic's own notes about a medicine are never read.
        $this->assertStringNotContainsString('`i`.`notes`', $sql);

        $this->assertSame([], $this->portal->prescriptionItems([], 50));
    }

    /** A prescription's own notes are where the clinic writes to itself, like a visit's. */
    public function test_a_prescriptions_notes_are_not_read(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->prescriptions($this->who(), null, 50)));

        $this->assertStringContainsString('`r`.`valid_until`', $sql);
        $this->assertStringNotContainsString('`r`.`notes`', $sql);
        // Who signed it, by name or by the name the row kept of a deleted vet.
        $this->assertStringContainsString('COALESCE(v.name, r.veterinarian_name) as vet', $sql);
    }

    /**
     * The stays on the history sheet: what was done and never where in the
     * building, which is the room all over again — and neither the ward's
     * standing orders nor the clinic's own notes. The discharge summary is
     * read, being the one of the three the clinic writes for the owner.
     */
    public function test_a_stays_cage_instructions_and_notes_are_not_read(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->stays($this->who(), 'P001', 50)));

        $this->assertStringContainsString('from `hospitalizations` as `y`', $sql);
        $this->assertStringContainsString('`y`.`discharge_notes`', $sql);
        $this->assertStringContainsString('COALESCE(v.name, y.veterinarian_name) as vet', $sql);
        $this->assertStringNotContainsString('cage', $sql);
        $this->assertStringNotContainsString('`y`.`instructions`', $sql);
        $this->assertStringNotContainsString('`y`.`notes`', $sql);
    }

    /**
     * A stay still going [367]: asked for by the ward's own status, bound, and
     * read without the cage, the standing orders or the notes — as the
     * sheet's stays are — and with what the owner is told to expect.
     */
    public function test_a_current_stay_is_asked_by_status_without_the_cage(): void
    {
        $queries = $this->captureQueries(fn () => $this->portal->currentStays($this->who(), null, 50));
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('`y`.`status` = ?', $sql);
        $this->assertContains('in', $this->bindingsOf($queries));
        $this->assertStringContainsString('`y`.`expected_discharge`', $sql);
        $this->assertStringNotContainsString('cage', $sql);
        $this->assertStringNotContainsString('`y`.`instructions`', $sql);
        $this->assertStringNotContainsString('`y`.`notes`', $sql);
    }

    /**
     * Every medication, for the sheet, asks the same row the narrow question
     * leaves alone — so it reads the same columns and no more: no notes, and
     * not the visit it came off.
     */
    public function test_the_whole_medication_history_reads_what_todays_does(): void
    {
        $all = $this->sqlOf($this->captureQueries(fn () => $this->portal->medications($this->who(), 'P001', 50)));
        $today = $this->sqlOf($this->captureQueries(
            fn () => $this->portal->currentMedications($this->who(), 'P001', '2026-03-01', 50)));

        $this->assertStringContainsString('`m`.`drug`', $all);
        $this->assertStringNotContainsString('`m`.`notes`', $all);
        $this->assertStringNotContainsString('`m`.`record_id`', $all);
        // The one difference is the question itself: the dates are not asked.
        $this->assertStringContainsString('`m`.`start_date` <= ?', $today);
        $this->assertStringNotContainsString('`m`.`start_date` <= ?', $all);
    }

    /**
     * A practice's letterhead is reached through its own owner row, so a
     * clinic that does not list this reader has nothing to join to.
     */
    public function test_a_letterhead_is_read_through_the_owner_row(): void
    {
        $queries = $this->captureQueries(fn () => $this->portal->letterhead($this->who(), 7));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `owners` as `o`', $sql);
        $this->assertStringContainsString('inner join `users` as `u` on `u`.`id` = `o`.`user_id`', $sql);
        $this->assertStringContainsString('`u`.`vat_number`', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains(7, $bindings);
        $this->assertContains('O004', $bindings);
        $this->assertNotContains('O001', $bindings, 'the other clinic heads no sheet of this one');
        // Headed by the practice's own name [330], as the clinic's own sheets are.
        $this->assertStringContainsString("coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`) as `name`", $sql);
        // Nothing of the clinic's account: a letterhead is five columns and a name.
        $this->assertStringNotContainsString('password', $sql);
    }

    /** A visit's notes are where a clinic writes to itself: never selected. */
    public function test_a_visits_notes_are_not_read(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->visits($this->who(), null, 50)));

        $this->assertStringContainsString('`h`.`diagnosis`', $sql);
        $this->assertStringNotContainsString('`h`.`notes`', $sql);
    }

    public function test_a_page_about_one_clinic_asks_about_that_clinic_alone(): void
    {
        $queries = $this->captureQueries(fn () => $this->portal->pet($this->who(), 7, 'P001'));

        $bindings = $this->bindingsOf($queries);
        $this->assertContains(7, $bindings);
        $this->assertContains('O004', $bindings);
        $this->assertNotContains('O001', $bindings, 'the other clinic has no part in this page');
        $this->assertContains('P001', $bindings);
    }

    /** @return array<string, callable> */
    private function reads(): array
    {
        $who = $this->who();

        return [
            'pets' => fn () => $this->portal->pets($who),
            'pet' => fn () => $this->portal->pet($who, 1, 'P001'),
            'appointments ahead' => fn () => $this->portal->appointments($who, null, true, 20),
            'appointments past' => fn () => $this->portal->appointments($who, 'P001', false, 20),
            'reminders' => fn () => $this->portal->dueReminders($who, null, '2026-03-01', '2026-03-07', 20),
            'stays' => fn () => $this->portal->stays($who, null, 20),
            'current stays' => fn () => $this->portal->currentStays($who, 'P001', 20),
            'medications' => fn () => $this->portal->medications($who, null, 20),
            'visits' => fn () => $this->portal->visits($who, null, 50),
            'shared files' => fn () => $this->portal->sharedFiles($who, null, 50),
            'one shared file' => fn () => $this->portal->findSharedFile($who, 3),
            'a photo' => fn () => $this->portal->petPhoto($who, 1, 'P001'),
            'prescriptions' => fn () => $this->portal->prescriptions($who, null, 50),
        ];
    }

    /**
     * What a pet is taking now: both halves of the day's test are **bindings**
     * — today is the app's day and not the database's — and the row is still
     * narrowed to the (clinic, owner) pairs like every other portal read.
     */
    public function test_the_current_medications_are_asked_for_by_the_day_as_a_binding(): void
    {
        $queries = $this->captureQueries(fn () => $this->portal->currentMedications($this->who(), 'P001', '2026-11-16', 50));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`m`.`start_date` <= ?', $sql);
        $this->assertStringContainsString('(`m`.`end_date` is null or `m`.`end_date` >= ?)', $sql);
        $this->assertStringNotContainsString('curdate', strtolower($sql));
        // The pairs, the pet, and the day twice: nothing of it is written into the SQL.
        $bindings = $this->bindingsOf($queries);
        $this->assertSame(['2026-11-16', '2026-11-16'], array_slice($bindings, -2));
        $this->assertContains('P001', $bindings);
    }

    /** A medication's notes are the clinic's own, and the visit behind it is its bookkeeping. */
    public function test_a_medications_notes_and_its_visit_are_not_read(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->portal->currentMedications($this->who(), null, '2026-11-16', 50)));

        $this->assertStringContainsString('`m`.`drug`', $sql);
        $this->assertStringContainsString('`m`.`frequency`', $sql);
        $this->assertStringNotContainsString('`m`.`notes`', $sql);
        $this->assertStringNotContainsString('`m`.`record_id`', $sql);
    }
}
