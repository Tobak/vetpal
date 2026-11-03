<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\MergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Duplicate species and breeds merged into one, their patients and breeds moving along. */
class MergeServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private MergeService $merge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        app()->setLocale('en');
        $this->merge = app(MergeService::class);
    }

    public function test_a_duplicate_species_merges_with_its_breeds_and_patients(): void
    {
        $dog = $this->speciesId('Dog');
        $labrador = $this->breedId('Dog', 'Labrador');
        // "Σκυλί": a duplicate of Dog, with its own Labrador (by English name) and a breed Dog doesn't have.
        $dup = $this->create('species', ['name' => 'Σκυλί', 'name_en' => 'Doggy']);
        $dupLab = $this->create('breeds', ['species_id' => $dup->species_id, 'name' => 'Λαμπραντορ Ρετριβερ', 'name_en' => 'Labrador']);
        $kokoni = $this->create('breeds', ['species_id' => $dup->species_id, 'name' => 'Κοκόνι', 'name_en' => 'Kokoni']);
        $rex = $this->makePatient(['name' => 'Ρεξ', 'species_id' => $dup->species_id, 'breed_id' => $dupLab->breed_id]);
        $azor = $this->makePatient(['name' => 'Αζόρ', 'species_id' => $dup->species_id, 'breed_id' => $kokoni->breed_id]);

        $p = $this->merge->preview('species', $dup->species_id, $dog);
        $this->assertSame(['Σκυλί', 'Σκύλος'], [$p['from'], $p['into']]);
        $this->assertSame([
            '2 patients will be linked to «Σκύλος».',
            'Breeds moved to «Σκύλος»: Κοκόνι',
            '«Λαμπραντορ Ρετριβερ» merged into «Λαμπραντόρ»',
            '«Σκυλί» will be deleted.',
        ], $p['details']);

        $r = $this->merge->merge('species', $dup->species_id, $dog);
        $this->assertSame(['message' => '«Σκυλί» was merged into «Σκύλος».', 'id' => $dog], $r);
        $this->assertDatabaseMissing('species', ['species_id' => $dup->species_id]);
        $this->assertDatabaseMissing('breeds', ['breed_id' => $dupLab->breed_id]);
        $this->assertDatabaseHas('breeds', ['breed_id' => $kokoni->breed_id, 'species_id' => $dog]);
        $this->assertDatabaseHas('patients', ['patient_id' => $rex->patient_id, 'species_id' => $dog, 'breed_id' => $labrador]);
        $this->assertDatabaseHas('patients', ['patient_id' => $azor->patient_id, 'species_id' => $dog, 'breed_id' => $kokoni->breed_id]);
    }

    public function test_a_breed_merges_only_into_a_breed_of_its_species(): void
    {
        $labrador = $this->breedId('Dog', 'Labrador');
        $dup = $this->create('breeds', ['species_id' => $this->speciesId('Dog'), 'name' => 'Labrador Retriever']);
        $luna = $this->makePatient(['breed_id' => $dup->breed_id]);

        $this->assertSame(['1 patients will be linked to «Λαμπραντόρ».', '«Labrador Retriever» will be deleted.'], $this->merge->preview('breeds', $dup->breed_id, $labrador)['details']);
        $this->merge->merge('breeds', $dup->breed_id, $labrador);
        $this->assertDatabaseHas('patients', ['patient_id' => $luna->patient_id, 'breed_id' => $labrador]);
        $this->assertDatabaseMissing('breeds', ['breed_id' => $dup->breed_id]);

        $this->expectExceptionObject(new RecordException(['Only breeds of the same species can be merged.']));
        $this->merge->merge('breeds', $labrador, $this->breedId('Cat', 'Persian'));
    }

    /**
     * A merge deletes the record it merges, so the clinic's first room can only
     * be the one merged **into** — the appointments come to it and the duplicate
     * goes. Refused by preview() as well: the clinic reads it there first.
     */
    public function test_the_first_room_is_merged_into_and_never_away(): void
    {
        $second = $this->create('rooms', ['name' => 'Χειρουργείο'])->room_id;
        $appointment = $this->create('appointments', ['patient_id' => $this->makePatient()->patient_id,
            'status' => 'scheduled', 'start_time' => '2026-11-02 10:00:00', 'room_id' => $second]);
        $refused = 'The first room is the one an appointment is put in when no room is chosen, '
            ."so it can't be deleted. Rename it instead, or delete one of the others.";

        foreach ([fn () => $this->merge->preview('rooms', 'W001', $second),
            fn () => $this->merge->merge('rooms', 'W001', $second)] as $try) {
            try {
                $try();
                $this->fail('«Αίθουσα 1» was merged away');
            } catch (RecordException $e) {
                $this->assertSame([$refused], $e->errors);
            }
        }
        $this->assertDatabaseHas('rooms', ['room_id' => 'W001', 'user_id' => $this->user->id]);

        // The other way round is an ordinary merge: its appointments move over.
        $this->merge->merge('rooms', $second, 'W001');
        $this->assertDatabaseMissing('rooms', ['room_id' => $second]);
        $this->assertDatabaseHas('appointments', ['appointment_id' => $appointment->appointment_id, 'room_id' => 'W001']);
    }

    public function test_refuses_itself_unknown_records_and_other_tables(): void
    {
        $dog = $this->speciesId('Dog');
        foreach ([['species', $dog, $dog, 422], ['species', $dog, 'S999', 404], ['owners', 'O001', 'O002', 404]] as [$table, $id, $into, $status]) {
            try {
                $this->merge->merge($table, $id, $into);
                $this->fail("$table $id → $into merged");
            } catch (RecordException $e) {
                $this->assertSame($status, $e->status, "$table $id → $into");
            }
        }
        $this->assertDatabaseHas('species', ['species_id' => $dog]);
    }

    public function test_over_http_with_a_login(): void
    {
        $dup = $this->create('species', ['name' => 'Γατούλα']);
        $cat = $this->speciesId('Cat');
        $this->getJson("/api/merge/species/{$dup->species_id}?into=$cat")->assertUnauthorized();
        $this->api()->getJson("/api/merge/species/{$dup->species_id}?into=$cat")->assertOk()->assertJsonPath('into', 'Γάτα');
        $this->api()->postJson("/api/merge/species/{$dup->species_id}", ['into' => $cat])->assertOk()->assertJsonPath('id', $cat);
        $this->api()->postJson('/api/merge/owners/O001', ['into' => 'O002'])->assertNotFound();
        $this->assertDatabaseMissing('species', ['species_id' => $dup->species_id]);
    }
}
