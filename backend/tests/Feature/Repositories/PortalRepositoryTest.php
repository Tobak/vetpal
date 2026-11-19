<?php

namespace Tests\Feature\Repositories;

use App\Models\User;
use App\Repositories\PortalRepository;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The portal's reads against a real database, with two clinics in it: what an
 * owner's address finds, and — the point of the whole class — what it does
 * not.
 */
class PortalRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PortalRepository $portal;

    private object $mine;

    private object $neighbours;

    private int $otherId;

    private object $atTheOther;

    protected function setUp(): void
    {
        parent::setUp();
        $this->portal = app(PortalRepository::class);
        $this->seedClinic();

        // Her own pet at this clinic, and a neighbour's pet at the same one.
        $hers = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->mine = $this->create('patients', ['owner_id' => $hers->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog')]);
        $neighbour = $this->create('owners', ['name' => 'Γείτονας', 'email' => 'neighbour@example.com']);
        $this->neighbours = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);

        // And a pet of hers at a second practice, which lists the same address.
        $other = $this->otherClinic();
        $this->otherId = (int) $other->id;
        $this->atTheOther = Tenant::act($this->otherId, function () {
            $hers = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);

            return $this->create('patients', ['owner_id' => $hers->owner_id, 'name' => 'Μίκα',
                'species_id' => $this->speciesId('Cat')]);
        });
    }

    private function who(bool $openOnly = true): PortalOwner
    {
        return PortalOwner::of(self::EMAIL, $this->portal->ownersByEmail(self::EMAIL, $openOnly));
    }

    public function test_the_address_finds_every_clinic_that_lists_it(): void
    {
        $who = $this->who();

        $this->assertCount(2, $who->pairs());
        // Both practices. Which comes first is the clinic's **name**, and the
        // factory gives each a made-up one, so the ids are compared as a set.
        $ids = array_column($who->clinics(), 'id');
        sort($ids);
        $this->assertSame([(int) $this->user->id, $this->otherId], $ids);
    }

    public function test_the_address_is_matched_whatever_case_it_was_typed_in(): void
    {
        Tenant::table('owners')->where('email', self::EMAIL)->update(['email' => 'Maria@Example.COM']);

        $this->assertCount(2, $this->who()->pairs());
    }

    /**
     * **Each practice by the name it calls itself** [330], and the account's
     * own name where it has not said — the one fallback that keeps every
     * clinic older than the column reading as it did. Both halves against a
     * real database, since the rule is SQL here (User::nameSql) and not PHP.
     */
    public function test_each_practice_is_named_by_what_it_calls_itself(): void
    {
        $this->user->clinic_name = 'Κτηνιατρείο Λευκός';
        $this->user->save();

        $named = collect($this->portal->ownersByEmail(self::EMAIL))
            ->keyBy(fn (object $row) => (int) $row->user_id);
        $this->assertSame('Κτηνιατρείο Λευκός', $named[(int) $this->user->id]->clinic);
        // The other practice has not said, so it is still its account's name.
        $this->assertSame(User::find($this->otherId)->name, $named[$this->otherId]->clinic);

        // And the sheet it prints for the owner is headed with the same name.
        $this->assertSame('Κτηνιατρείο Λευκός',
            $this->portal->letterhead($this->who(), (int) $this->user->id)->name);
    }

    public function test_an_address_nobody_lists_finds_nothing(): void
    {
        $this->assertSame([], $this->portal->ownersByEmail('nobody@example.com'));
    }

    public function test_a_closed_clinic_is_left_out_of_what_is_shown_but_not_of_who_lists_them(): void
    {
        $this->user->ends_at = now()->subDay();
        $this->user->save();

        $this->assertCount(1, $this->who()->pairs(), 'what the portal shows');
        $this->assertCount(2, $this->who(openOnly: false)->pairs(), 'whether the account still belongs to anybody');
    }

    public function test_a_deactivated_clinic_is_left_out_as_well(): void
    {
        $this->user->active = false;
        $this->user->save();

        $this->assertCount(1, $this->who()->pairs());
        $this->assertCount(2, $this->who(openOnly: false)->pairs());
    }

    public function test_her_pets_are_hers_at_both_practices_and_nobody_elses(): void
    {
        $names = array_map(fn (object $p) => (string) $p->name, $this->portal->pets($this->who()));
        sort($names);

        $this->assertSame(['Λούνα', 'Μίκα'], $names);
    }

    public function test_an_owner_reads_what_the_animal_is_in_their_own_language(): void
    {
        // [294] The clinic's own words for everything, except that a species
        // and a breed carry an English name beside the stored one and the
        // portal is read by whoever the owner is.
        app()->setLocale('en');
        $english = $this->portal->pet($this->who(), $this->user->id, $this->mine->patient_id);
        app()->setLocale('el');
        $greek = $this->portal->pet($this->who(), $this->user->id, $this->mine->patient_id);

        $this->assertSame('Dog', $english->species);
        $this->assertSame('Σκύλος', $greek->species);
    }

    public function test_a_pet_is_the_clinic_and_the_code_together(): void
    {
        $who = $this->who();

        $this->assertSame('Λούνα', $this->portal->pet($who, $this->user->id, $this->mine->patient_id)->name);
        $this->assertSame('Μίκα', $this->portal->pet($who, $this->otherId, $this->atTheOther->patient_id)->name);
        // The neighbour's code at her own clinic: not hers.
        $this->assertNull($this->portal->pet($who, $this->user->id, $this->neighbours->patient_id));
    }

    public function test_the_neighbours_records_are_never_among_hers(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        foreach ([$this->mine->patient_id => 'Δικό της', $this->neighbours->patient_id => 'Του γείτονα'] as $pet => $why) {
            $this->create('appointments', ['patient_id' => $pet, 'room_id' => $this->roomId(),
                'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled', 'reason' => $why]);
            $this->create('clinical_history', ['patient_id' => $pet, 'visit_date' => now()->format('Y-m-d'), 'complaint' => $why]);
        }

        $reasons = array_map(fn (object $a) => $a->reason, $this->portal->appointments($this->who(), null, true, 50));
        $complaints = array_map(fn (object $v) => $v->complaint, $this->portal->visits($this->who(), null, 50));

        $this->assertSame(['Δικό της'], $reasons);
        $this->assertSame(['Δικό της'], $complaints);
    }

    public function test_an_appointment_gone_by_is_read_apart_from_one_still_ahead(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->create('appointments', ['patient_id' => $this->mine->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled', 'reason' => 'Μελλοντικό']);
        $this->create('appointments', ['patient_id' => $this->mine->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->subDay()->format('Y-m-d 10:00:00'), 'status' => 'completed', 'reason' => 'Περασμένο']);

        $this->assertSame(['Μελλοντικό'], array_map(fn (object $a) => $a->reason,
            $this->portal->appointments($this->who(), null, true, 50)));
        $this->assertSame(['Περασμένο'], array_map(fn (object $a) => $a->reason,
            $this->portal->appointments($this->who(), null, false, 50)));
    }

    public function test_a_reminder_due_today_still_counts(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $reminder = $this->create('reminders', ['patient_id' => $this->mine->patient_id, 'title' => 'Σήμερα',
            'start_date' => now()->format('Y-m-d'), 'every_days' => 0, 'every_months' => 0, 'every_years' => 0]);
        Tenant::table('notifications')->insert(Tenant::row('notifications', ['reminder_id' => $reminder->reminder_id,
            'patient_id' => $this->mine->patient_id, 'due_date' => now()->format('Y-m-d')]));
        Tenant::table('notifications')->insert(Tenant::row('notifications', ['reminder_id' => $reminder->reminder_id,
            'patient_id' => $this->mine->patient_id, 'due_date' => now()->subDay()->format('Y-m-d')]));

        $due = $this->portal->dueReminders($this->who(), null, now()->format('Y-m-d'), now()->addDays(6)->format('Y-m-d'), 50);

        $this->assertCount(1, $due);
        $this->assertSame(now()->format('Y-m-d'), $due[0]->due_date);
        $this->assertSame('Σήμερα', $due[0]->title);
    }

    public function test_a_reminder_past_the_week_asked_for_is_not_read(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $reminder = $this->create('reminders', ['patient_id' => $this->mine->patient_id, 'title' => 'Του χρόνου',
            'start_date' => now()->format('Y-m-d'), 'every_days' => 0, 'every_months' => 0, 'every_years' => 0]);
        foreach ([6, 7, 40] as $days) {
            Tenant::table('notifications')->insert(Tenant::row('notifications', ['reminder_id' => $reminder->reminder_id,
                'patient_id' => $this->mine->patient_id, 'due_date' => now()->addDays($days)->format('Y-m-d')]));
        }

        // Today and the six days after it, both ends counted: the seventh day
        // ahead is already outside the week and the fortieth is nowhere near it.
        $due = $this->portal->dueReminders($this->who(), null, now()->format('Y-m-d'), now()->addDays(6)->format('Y-m-d'), 50);

        $this->assertSame([now()->addDays(6)->format('Y-m-d')], array_map(fn (object $r) => $r->due_date, $due));
    }

    /**
     * The history sheet's own two reads: the stays and every medication, both
     * of them a pet's records and so narrowed through the patient. A
     * neighbour's animal is in neither, which is the whole of the question.
     */
    public function test_the_stays_and_the_medication_history_are_their_pets_alone(): void
    {
        $this->create('hospitalizations', ['patient_id' => $this->mine->patient_id, 'reason' => 'Παρακολούθηση',
            'admitted_at' => '2026-11-02 10:00:00', 'status' => 'discharged', 'discharged_at' => '2026-11-04 12:00:00',
            'discharge_notes' => 'Ξεκούραση μία εβδομάδα']);
        $this->create('hospitalizations', ['patient_id' => $this->neighbours->patient_id, 'reason' => 'Του γείτονα',
            'admitted_at' => '2026-11-02 10:00:00', 'status' => 'in']);
        $this->create('medications', ['patient_id' => $this->mine->patient_id, 'drug' => 'Αμοξικιλλίνη',
            'start_date' => '2020-01-01', 'end_date' => '2020-01-10']);
        $this->create('medications', ['patient_id' => $this->neighbours->patient_id, 'drug' => 'Του γείτονα',
            'start_date' => '2026-11-02']);

        $stays = $this->portal->stays($this->who(), null, 50);
        $medications = $this->portal->medications($this->who(), null, 50);

        $this->assertSame(['Παρακολούθηση'], array_map(fn (object $r) => $r->reason, $stays));
        $this->assertSame('Ξεκούραση μία εβδομάδα', $stays[0]->discharge_notes);
        // A course that ended years ago is in the history and not in «today».
        $this->assertSame(['Αμοξικιλλίνη'], array_map(fn (object $r) => $r->drug, $medications));
        $this->assertSame([], $this->portal->currentMedications($this->who(), null, '2026-11-02', 50));
    }

    /** The letterhead comes through the owner row, so only a clinic of theirs has one. */
    /**
     * In hospital now [367]: a stay of theirs still going, and not one that
     * has ended nor a neighbour's animal in the next cage.
     */
    public function test_only_their_pets_stays_still_going_are_current(): void
    {
        $this->create('hospitalizations', ['patient_id' => $this->mine->patient_id, 'reason' => 'Παρακολούθηση',
            'admitted_at' => '2026-11-02 10:00:00', 'status' => 'discharged', 'discharged_at' => '2026-11-04 12:00:00']);
        $this->create('hospitalizations', ['patient_id' => $this->mine->patient_id, 'reason' => 'Γαστρεντερίτιδα',
            'admitted_at' => '2026-11-18 21:30:00', 'status' => 'in', 'expected_discharge' => '2026-11-21']);
        $this->create('hospitalizations', ['patient_id' => $this->neighbours->patient_id, 'reason' => 'Του γείτονα',
            'admitted_at' => '2026-11-18 10:00:00', 'status' => 'in']);

        $stays = $this->portal->currentStays($this->who(), null, 50);

        $this->assertSame(['Γαστρεντερίτιδα'], array_map(fn (object $r) => $r->reason, $stays));
        $this->assertSame('2026-11-21', $stays[0]->expected_discharge);
    }

    public function test_a_letterhead_is_only_a_clinic_that_lists_them(): void
    {
        $head = $this->portal->letterhead($this->who(), $this->otherId);

        $this->assertNotNull($head);
        $this->assertSame(User::find($this->otherId)?->name, $head->name);
        // A clinic that does not list this address heads no sheet of theirs.
        $this->assertNull($this->portal->letterhead(PortalOwner::of('nobody@example.com', []), $this->otherId));
    }

    public function test_a_reader_no_clinic_lists_reads_nothing_at_all(): void
    {
        $nobody = PortalOwner::of('nobody@example.com', []);

        $this->assertSame([], $this->portal->pets($nobody));
        $this->assertSame([], $this->portal->appointments($nobody, null, true, 50));
        $this->assertSame([], $this->portal->visits($nobody, null, 50));
        $this->assertSame([], $this->portal->dueReminders($nobody, null, now()->format('Y-m-d'), now()->addDays(6)->format('Y-m-d'), 50));
        $this->assertSame([], $this->portal->sharedFiles($nobody, null, 50));
        $this->assertSame([], $this->portal->prescriptions($nobody, null, 50));
        $this->assertNull($this->portal->findSharedFile($nobody, 1));
        $this->assertNull($this->portal->pet($nobody, $this->user->id, $this->mine->patient_id));
    }

    /**
     * A prescription of hers, newest first, with the vet who signed it — and
     * never the neighbour's, whose pet is at the very same practice.
     */
    public function test_her_prescriptions_are_hers_at_both_practices_and_nobody_elses(): void
    {
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Παπαδοπούλου', 'status' => 'active']);
        foreach ([$this->mine->patient_id => '2026-11-10', $this->neighbours->patient_id => '2026-11-12'] as $pet => $day) {
            $this->create('prescriptions', ['patient_id' => $pet, 'veterinarian_id' => $vet->veterinarian_id,
                'issued_on' => $day, 'valid_until' => '2026-12-01']);
        }
        $hersAtTheOther = Tenant::act($this->otherId, function () {
            $vet = $this->create('veterinarians', ['name' => 'Κώστας Δήμου', 'status' => 'active']);

            return $this->create('prescriptions', ['patient_id' => $this->atTheOther->patient_id,
                'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-14']);
        });

        $read = $this->portal->prescriptions($this->who(), null, 50);

        // Both practices, newest first, and not the neighbour's.
        $this->assertSame(['2026-11-14', '2026-11-10'], array_map(fn (object $r) => $r->issued_on, $read));
        $this->assertSame(['Μίκα', 'Λούνα'], array_map(fn (object $r) => $r->patient, $read));
        $this->assertSame(['Κώστας Δήμου', 'Ελένη Παπαδοπούλου'], array_map(fn (object $r) => $r->vet, $read));
        $this->assertSame($hersAtTheOther->prescription_id, $read[0]->prescription_id);

        // Narrowed to one pet, it is that pet's alone.
        $atThisOne = $this->portal->prescriptions($this->who()->at((int) $this->user->id), $this->mine->patient_id, 50);
        $this->assertSame(['Λούνα'], array_map(fn (object $r) => $r->patient, $atThisOne));
    }

    public function test_the_medicines_are_read_by_the_keys_of_prescriptions_already_hers(): void
    {
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active']);
        $hers = $this->create('prescriptions', ['patient_id' => $this->mine->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-10']);
        $this->create('prescription_items', ['prescription_id' => $hers->prescription_id, 'medicine' => 'Αμοξικιλλίνη']);
        $neighbours = $this->create('prescriptions', ['patient_id' => $this->neighbours->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-10']);
        $this->create('prescription_items', ['prescription_id' => $neighbours->prescription_id, 'medicine' => 'Κεφαλεξίνη']);

        $keys = [['user_id' => (int) $this->user->id, 'prescription_id' => $hers->prescription_id]];
        $items = $this->portal->prescriptionItems($keys, 50);

        $this->assertSame(['Αμοξικιλλίνη'], array_map(fn (object $i) => $i->medicine, $items));
        // The same code at another clinic is another prescription altogether.
        $this->assertSame([], $this->portal->prescriptionItems(
            [['user_id' => $this->otherId, 'prescription_id' => $hers->prescription_id]], 50));
    }
}
