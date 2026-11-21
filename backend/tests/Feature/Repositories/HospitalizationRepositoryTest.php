<?php

namespace Tests\Feature\Repositories;

use App\Repositories\HospitalizationRepository;
use App\Services\RecordService;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** The ward's reads against the real database. */
class HospitalizationRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private HospitalizationRepository $ward;

    private RecordService $records;

    private string $cage;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-16 10:00:00');
        app()->setLocale('en');
        $this->seedClinic();
        $this->ward = app(HospitalizationRepository::class);
        $this->records = app(RecordService::class);
        $this->cage = $this->records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admit(string $patient, string $at, array $over = []): string
    {
        return $this->records->create('hospitalizations', $over + [
            'patient_id' => $patient, 'cage_id' => $this->cage, 'status' => 'in',
            'admitted_at' => $at, 'reason' => 'Παρακολούθηση',
        ])['id'];
    }

    private function pet(string $name): string
    {
        return $this->create('patients', ['owner_id' => $this->create('owners', ['name' => "Owner of $name"])->owner_id,
            'name' => $name, 'species_id' => $this->speciesId('Dog')])->patient_id;
    }

    public function test_the_longest_stay_is_at_the_top_of_the_board(): void
    {
        $first = $this->admit($this->pet('Λούνα'), '2026-11-14 20:00');
        $second = $this->admit($this->pet('Μίλο'), '2026-11-16 08:00');

        $rows = $this->ward->current(20);

        $this->assertSame([$first, $second], array_column($rows, 'stay_id'));
        $this->assertSame(['Λούνα', 'Μίλο'], array_column($rows, 'patient'));
        $this->assertSame('Owner of Λούνα', $rows[0]->owner);
        $this->assertSame('Κλουβί 1', $rows[0]->cage);
    }

    public function test_only_the_open_stays_are_on_it(): void
    {
        $in = $this->admit($this->pet('Λούνα'), '2026-11-14 20:00');
        $gone = $this->admit($this->pet('Μίλο'), '2026-11-15 09:00');
        $this->records->update('hospitalizations', $gone, [
            'patient_id' => Tenant::table('hospitalizations')->where('stay_id', $gone)->value('patient_id'),
            'cage_id' => $this->cage, 'admitted_at' => '2026-11-15 09:00', 'reason' => 'Παρακολούθηση',
            'status' => 'discharged', 'discharged_at' => '2026-11-16 09:00',
        ]);

        $this->assertSame([$in], array_column($this->ward->current(20), 'stay_id'));
        $this->assertSame(1, $this->ward->openCount());
    }

    /** The last check of each stay, in one read, and null for a sheet nobody has written. */
    public function test_the_board_carries_the_last_check_of_each_stay(): void
    {
        $looked = $this->admit($this->pet('Λούνα'), '2026-11-14 20:00');
        $this->admit($this->pet('Μίλο'), '2026-11-15 08:00');
        foreach (['2026-11-15 22:00', '2026-11-16 06:30', '2026-11-16 09:45'] as $when) {
            $this->records->create('hospital_entries', ['stay_id' => $looked, 'checked_at' => $when]);
        }

        $rows = $this->ward->current(20);

        $this->assertSame('2026-11-16 09:45:00', (string) $rows[0]->last_checked_at);
        $this->assertNull($rows[1]->last_checked_at);
    }

    public function test_the_board_is_capped_and_counted_apart(): void
    {
        foreach (['Λούνα', 'Μίλο', 'Ρεξ'] as $i => $name) {
            $this->admit($this->pet($name), '2026-11-1'.(4 + $i).' 09:00');
        }

        $this->assertCount(2, $this->ward->current(2));
        $this->assertSame(3, $this->ward->openCount());
    }

    public function test_another_clinics_stays_are_never_read(): void
    {
        $this->admit($this->pet('Λούνα'), '2026-11-14 20:00');
        $other = $this->otherClinic();

        Tenant::act($other->id, function () {
            $this->assertSame([], $this->ward->current(20));
            $this->assertSame(0, $this->ward->openCount());
            // A code of this clinic's is nothing of theirs, even by its own name.
            $this->assertNull($this->ward->openFor('P001', ''));
            $this->assertSame([], $this->ward->openInCage('D001', ''));
        });
    }

    public function test_the_open_stay_of_an_animal_leaves_the_row_being_saved_out(): void
    {
        $pet = $this->pet('Λούνα');
        $stay = $this->admit($pet, '2026-11-14 20:00');

        // Asked about itself, it finds nothing — which is what makes saving an
        // open stay again an ordinary edit rather than a second admission.
        $this->assertNull($this->ward->openFor($pet, $stay));
        $found = $this->ward->openFor($pet, 'Y999');
        $this->assertNotNull($found);
        $this->assertSame($stay, $found->stay_id);
        $this->assertSame('2026-11-14 20:00:00', (string) $found->admitted_at);
    }

    public function test_what_else_is_in_the_cage_comes_with_its_animals_name(): void
    {
        $mine = $this->admit($this->pet('Λούνα'), '2026-11-14 20:00');
        $other = $this->admit($this->pet('Μίλο'), '2026-11-15 08:00');

        $rows = $this->ward->openInCage($this->cage, $mine);

        $this->assertSame([$other], array_column($rows, 'stay_id'));
        $this->assertSame('Μίλο', $rows[0]->patient);
    }

    /**
     * A stay whose pet has been deleted stays on the board under the name it
     * kept: an animal in a cage is not taken off the ward because its record
     * was tidied up this morning.
     */
    public function test_a_stay_whose_pet_is_gone_is_still_on_the_board(): void
    {
        $pet = $this->pet('Λούνα');
        $stay = $this->admit($pet, '2026-11-14 20:00');
        // An animal in hospital is not deleted any more ('held_by'), so this is a
        // stay left open from before that rule: discharged to let the pet go,
        // then opened again under the service's feet.
        DB::table('hospitalizations')->where('stay_id', $stay)->update(['status' => 'discharged', 'discharged_at' => '2026-11-15 10:00:00']);
        $this->records->delete('patients', $pet);
        DB::table('hospitalizations')->where('stay_id', $stay)->update(['status' => 'in', 'discharged_at' => null]);

        $rows = $this->ward->current(20);

        $this->assertSame([$stay], array_column($rows, 'stay_id'));
        $this->assertStringContainsString('Λούνα', (string) $rows[0]->patient);
        $this->assertNull($rows[0]->patient_id);
        $this->assertNull($rows[0]->owner);
    }
}
