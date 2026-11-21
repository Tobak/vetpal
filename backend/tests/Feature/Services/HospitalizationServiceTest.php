<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\HospitalizationService;
use App\Services\RecordService;
use App\Support\Tenant;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * A stay through the door every way in uses — App\Services\RecordService, the
 * generic API's own — on the real database: what it refuses, what it only
 * says, and what the ward reads afterwards.
 */
class HospitalizationServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private string $patient;

    private string $cage;

    private RecordService $records;

    protected function setUp(): void
    {
        parent::setUp();
        // The hours are the whole point of a ward, so they are pinned rather
        // than left to the moment the suite happens to run.
        Carbon::setTestNow('2026-11-16 10:00:00');
        app()->setLocale('en');
        $this->seedClinic();
        $this->records = app(RecordService::class);
        $this->patient = $this->makePatient()->patient_id;
        $this->cage = $this->records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{id: string, data: array} */
    private function admit(array $over = []): array
    {
        return $this->records->create('hospitalizations', $over + [
            'patient_id' => $this->patient, 'cage_id' => $this->cage, 'status' => 'in',
            'admitted_at' => '2026-11-16 09:30', 'reason' => 'Γαστρεντερίτιδα',
        ]);
    }

    /**
     * The card posts every field of the form, not the one that changed, and
     * App\Services\RecordService asks the same of any other way in: a
     * required field left out of an update is missing, not unchanged.
     *
     * @return array<string, mixed>
     */
    private function save(string $id, array $over): array
    {
        return $this->records->update('hospitalizations', $id, $over + [
            'patient_id' => $this->patient, 'cage_id' => $this->cage, 'status' => 'in',
            'admitted_at' => '2026-11-16 09:30', 'reason' => 'Γαστρεντερίτιδα',
        ]);
    }

    public function test_an_admission_is_numbered_and_open(): void
    {
        $stay = $this->admit();

        $this->assertSame('Y001', $stay['id']);
        $this->assertSame('in', $stay['data']['status']);
        $this->assertSame('2026-11-16 09:30:00', $stay['data']['admitted_at']);
        $this->assertNull($stay['data']['discharged_at']);
    }

    public function test_the_same_animal_is_not_admitted_twice(): void
    {
        $this->admit();
        try {
            $this->admit();
            $this->fail('the animal was admitted twice');
        } catch (RecordException $e) {
            $this->assertSame(['Λούνα is already in hospital, since 2026-11-16 09:30.'], $e->errors);
        }
        $this->assertSame(1, DB::table('hospitalizations')->count());
    }

    /** Discharged, it is out of the ward and the cage, and may come in again. */
    public function test_an_animal_that_has_gone_home_can_be_admitted_again(): void
    {
        $first = $this->admit();
        $this->save($first['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 18:00']);

        $second = $this->admit(['admitted_at' => '2026-11-20 11:00']);

        $this->assertSame('Y002', $second['id']);
        $this->assertSame(1, DB::table('hospitalizations')->where('status', 'in')->count());
    }

    public function test_a_stay_that_has_ended_is_refused_without_the_hour_it_ended(): void
    {
        $stay = $this->admit();
        try {
            $this->save($stay['id'], ['status' => 'discharged']);
            $this->fail('a discharge with no hour was accepted');
        } catch (RecordException $e) {
            $this->assertSame(['«Discharged» is needed once the animal has left.'], $e->errors);
        }
        $this->assertSame('in', DB::table('hospitalizations')->where('stay_id', $stay['id'])->value('status'));
    }

    /**
     * The rule holds for a **partial** update too: a save naming only the
     * status is checked against the row as it stands, which is what the
     * validator seeing the stored row merged in is for.
     */
    public function test_putting_an_animal_back_in_empties_the_discharge_it_had(): void
    {
        $stay = $this->admit();
        $this->save($stay['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 18:00',
            'discharge_notes' => 'Καλή πορεία']);
        $this->assertSame('2026-11-16 18:00:00', DB::table('hospitalizations')->where('stay_id', $stay['id'])->value('discharged_at'));

        // Back in: the two Discharge fields are emptied by the Registry's 'only_if',
        // so the board can never hold an animal that has gone home.
        $back = $this->save($stay['id'], ['status' => 'in', 'discharged_at' => '2026-11-16 18:00',
            'discharge_notes' => 'Καλή πορεία']);

        $this->assertNull($back['discharged_at']);
        $this->assertNull($back['discharge_notes']);
    }

    public function test_the_hour_it_left_must_be_after_the_hour_it_came_in(): void
    {
        $stay = $this->admit();
        try {
            $this->save($stay['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 08:00']);
            $this->fail('it left before it came in');
        } catch (RecordException $e) {
            // The Registry's own 'after' rule, not this feature's: one message for
            // every pair of times in the app.
            $this->assertSame(['«Discharged» must be after «admitted»'], $e->errors);
        }
    }

    public function test_the_day_it_is_expected_out_cannot_be_before_the_day_it_came_in(): void
    {
        try {
            $this->admit(['expected_discharge' => '2026-11-15']);
            $this->fail('it was expected out the day before it came in');
        } catch (RecordException $e) {
            $this->assertSame(['«Expected out» can\'t be before «admitted»'], $e->errors);
        }
    }

    /* ----------------------------------------- what is said and not refused */

    public function test_a_second_animal_in_the_same_cage_is_saved_and_said(): void
    {
        $this->admit();
        $other = $this->create('patients', ['owner_id' => DB::table('owners')->value('owner_id'),
            'name' => 'Μίλο', 'species_id' => $this->speciesId('Cat')])->patient_id;

        $second = $this->records->create('hospitalizations', [
            'patient_id' => $other, 'cage_id' => $this->cage, 'status' => 'in',
            'admitted_at' => '2026-11-16 10:00', 'reason' => 'Παρακολούθηση',
        ]);

        // Saved — two kittens in one cage is a real thing — and said.
        $this->assertSame(2, DB::table('hospitalizations')->where('status', 'in')->count());
        $this->assertSame(['Cage «Κλουβί 1» already has Λούνα in it, in since 2026-11-16 09:30.'],
            app(HospitalizationService::class)->rowWarnings($second['data']));
    }

    public function test_the_first_animal_in_a_cage_is_worth_no_word(): void
    {
        $stay = $this->admit();

        $this->assertSame([], app(HospitalizationService::class)->rowWarnings($stay['data']));
    }

    /* --------------------------------------------------------- the vitals */

    public function test_a_check_keeps_the_oxygen_saturation_it_was_given(): void
    {
        $stay = $this->admit();

        $line = $this->records->create('hospital_entries', ['stay_id' => $stay['id'],
            'checked_at' => '2026-11-16 11:00', 'pulse_bpm' => '120', 'spo2_pct' => '96']);

        $this->assertSame(96, (int) DB::table('hospital_entries')->where('sheet_id', $line['id'])->value('spo2_pct'));
    }

    /** A percentage has a ceiling, and it is the Registry's `max` that says so: there is no CHECK constraint anywhere in this schema. */
    public function test_an_oxygen_saturation_over_a_hundred_is_refused(): void
    {
        $stay = $this->admit();

        $this->expectException(RecordException::class);
        $this->records->create('hospital_entries', ['stay_id' => $stay['id'],
            'checked_at' => '2026-11-16 11:00', 'spo2_pct' => '101']);
    }

    /* ------------------------------------------------------------ the ward */

    public function test_the_board_reads_the_open_stays_with_their_sheet(): void
    {
        $stay = $this->admit(['expected_discharge' => '2026-11-18']);
        $this->records->create('hospital_entries', ['stay_id' => $stay['id'], 'checked_at' => '2026-11-16 08:15',
            'temperature_c' => '38,5', 'food' => 'little']);
        $this->records->create('hospital_entries', ['stay_id' => $stay['id'], 'checked_at' => '2026-11-16 12:00',
            'temperature_c' => '38,9', 'given' => 'Ringer 20 ml/h']);

        $board = app(HospitalizationService::class)->board();

        $this->assertSame(1, $board['count']);
        $this->assertSame(CarbonImmutable::now()->toDateString() > '2026-11-18' ? 1 : 0, $board['overdue']);
        $this->assertSame('Λούνα', $board['rows'][0]['patient']);
        $this->assertSame('Μαρία Παπαδοπούλου', $board['rows'][0]['owner']);
        $this->assertSame('Κλουβί 1', $board['rows'][0]['cage']);
        $this->assertSame('2026-11-16 09:30', $board['rows'][0]['admitted_at']);
        $this->assertSame('2026-11-18', $board['rows'][0]['expected_discharge']);
        // The last of the two, which is what a ward is asked: when was it looked at.
        $this->assertSame('2026-11-16 12:00', $board['rows'][0]['last_checked_at']);
    }

    /**
     * An animal in hospital can't be deleted, by itself or with its owner; once
     * discharged it can.
     */
    public function test_an_animal_in_hospital_is_not_deleted_until_discharged(): void
    {
        $stay = $this->admit();
        $owner = (string) $this->records->show('patients', $this->patient)['data']['owner_id'];
        foreach ([['patients', $this->patient], ['owners', $owner]] as [$table, $id]) {
            try {
                $this->records->delete($table, $id);
                $this->fail("$table deleted");
            } catch (RecordException $e) {
                $this->assertSame(409, $e->status);
                $this->assertStringContainsString('is in hospital right now', $e->errors[0]);
            }
        }
        $this->assertSame(1, app(HospitalizationService::class)->inWard());

        $this->save($stay['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 12:00']);
        $this->records->delete('patients', $this->patient);
        $this->assertNull($this->records->show('hospitalizations', $stay['id'])['data']['patient_id']);
    }

    public function test_a_discharged_stay_is_off_the_board(): void
    {
        $stay = $this->admit();
        $this->save($stay['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 18:00']);

        $board = app(HospitalizationService::class)->board();

        $this->assertSame(0, $board['count']);
        $this->assertSame([], $board['rows']);
    }

    /**
     * The number on the menu's badge: how many are in **now**, which is a
     * state and not an event — a stay discharged leaves it and the same stay
     * put back in joins it again.
     */
    public function test_the_ward_count_follows_what_is_in_now(): void
    {
        $ward = app(HospitalizationService::class);
        $this->assertSame(0, $ward->inWard());

        $stay = $this->admit();
        $this->assertSame(1, $ward->inWard());

        $this->save($stay['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 18:00']);
        $this->assertSame(0, $ward->inWard());

        $this->save($stay['id'], ['status' => 'in']);
        $this->assertSame(1, $ward->inWard());
    }

    /** And it is one practice's own, as the board is. */
    public function test_another_clinics_ward_is_not_counted_in_this_ones(): void
    {
        $this->admit();
        $other = $this->otherClinic();

        $this->assertSame(0, Tenant::act($other->id, fn () => app(HospitalizationService::class)->inWard()));
    }

    public function test_another_clinics_ward_is_not_in_this_ones(): void
    {
        $this->admit();
        $other = $this->otherClinic();

        $board = Tenant::act($other->id, fn () => app(HospitalizationService::class)->board());

        $this->assertSame(0, $board['count']);
    }

    /* ----------------------------------- what outlives what it was about */

    public function test_a_deleted_pet_leaves_the_stay_under_the_name_it_kept(): void
    {
        // Discharged first: an animal still in hospital is not deleted (the
        // Registry's 'held_by', test_an_animal_in_hospital_is_not_deleted_until_discharged).
        $stay = $this->admit(['status' => 'discharged', 'discharged_at' => '2026-11-16 12:00']);
        $this->records->create('hospital_entries', ['stay_id' => $stay['id'], 'checked_at' => '2026-11-16 08:15']);
        $this->records->delete('patients', $this->patient);

        $row = DB::table('hospitalizations')->where('stay_id', $stay['id'])->first();
        $this->assertNotNull($row, 'the stay went with the pet');
        $this->assertNull($row->patient_id);
        $this->assertStringContainsString('Λούνα', (string) $row->patient_name);
        // The sheet is part of the stay and stands with it.
        $this->assertSame(1, DB::table('hospital_entries')->count());
    }

    public function test_a_deleted_cage_only_clears_the_link_and_the_stay_keeps_its_name(): void
    {
        $stay = $this->admit();
        $this->records->delete('cages', $this->cage);

        $row = DB::table('hospitalizations')->where('stay_id', $stay['id'])->first();
        $this->assertNull($row->cage_id);
        $this->assertSame('Κλουβί 1', (string) $row->cage_name);
        $this->assertSame('Κλουβί 1', app(HospitalizationService::class)->board()['rows'][0]['cage']);
    }

    /**
     * The cages' own list answers «is it free?»: the generic list of cages
     * carries, beside its rows, what is in each of them now — an open stay's
     * animal, two where two share a cage, and nothing for a cage nobody is in
     * or for one whose animal has gone home.
     */
    public function test_the_cage_list_says_what_is_in_each_cage_now(): void
    {
        $empty = $this->records->create('cages', ['name' => 'Κλουβί 2', 'kind' => 'cage'])['id'];
        $stay = $this->admit();
        $other = $this->makePatient(['name' => 'Μίτση'])->patient_id;
        $this->records->create('hospitalizations', ['patient_id' => $other, 'cage_id' => $this->cage,
            'status' => 'in', 'admitted_at' => '2026-11-16 09:45', 'reason' => 'Παρακολούθηση']);

        $list = $this->records->list('cages', $this->records->listOptions('cages', []), 0, 25);

        // Longest in first, as the board is read; the empty cage says nothing at all.
        $this->assertSame([$this->cage => ['Λούνα', 'Μίτση']], $list['occupants']);
        $this->assertArrayNotHasKey($empty, $list['occupants']);

        // Discharged, and the cage is free the moment it is: the column is the
        // open stays and never the ones a cage has ever held.
        $this->save($stay['id'], ['status' => 'discharged', 'discharged_at' => '2026-11-16 12:00']);
        $again = $this->records->list('cages', $this->records->listOptions('cages', []), 0, 25);
        $this->assertSame([$this->cage => ['Μίτση']], $again['occupants']);
    }

    /** Every other table asks nobody what is in it: no class, no query, nothing. */
    public function test_a_table_with_no_occupant_answers_an_empty_one(): void
    {
        $this->admit();

        $list = $this->records->list('patients', $this->records->listOptions('patients', []), 0, 25);

        $this->assertSame([], $list['occupants']);
    }

    public function test_deleting_a_stay_takes_its_sheet_with_it(): void
    {
        $stay = $this->admit();
        $this->records->create('hospital_entries', ['stay_id' => $stay['id'], 'checked_at' => '2026-11-16 08:15']);

        $this->records->delete('hospitalizations', $stay['id']);

        $this->assertSame(0, DB::table('hospital_entries')->count());
    }
}
