<?php

namespace Tests\Unit\Services;

use App\Repositories\RecordRepository;
use App\Services\ReferenceDataService;
use Mockery;
use Tests\TestCase;

class ReferenceDataServiceTest extends TestCase
{
    public function test_skips_when_the_species_and_the_room_are_there(): void
    {
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('count')->with('species')->andReturn(3);
        $records->shouldReceive('count')->with('rooms')->andReturn(1);
        $records->shouldNotReceive('insertWithNewId');
        $this->assertFalse((new ReferenceDataService($records))->seedIfEmpty());
    }

    /**
     * The two halves are asked apart: every clinic opened before rooms existed
     * has species already and still needs its room.
     */
    public function test_a_clinic_with_species_but_no_room_still_gets_one(): void
    {
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('count')->with('species')->andReturn(8);
        $records->shouldReceive('count')->with('rooms')->andReturn(0);
        $records->shouldReceive('insertWithNewId')->once()->with('rooms', ['name' => 'Room 1'])->andReturn('W001');

        $this->assertTrue((new ReferenceDataService($records))->seedIfEmpty());
    }

    /** The room's name is written in the language the account was opened in, and never again. */
    public function test_the_room_is_named_in_the_clinics_own_language(): void
    {
        app()->setLocale('el');
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('count')->with('rooms')->andReturn(0);
        $records->shouldReceive('insertWithNewId')->once()->with('rooms', ['name' => 'Αίθουσα 1'])->andReturn('W001');

        $this->assertTrue((new ReferenceDataService($records))->seedRoomIfEmpty());
    }

    /**
     * A clinic opened in Spanish reads Spanish names, keeps the English one
     * beside each, and starts with Spain's own breeds and not Greece's.
     */
    public function test_a_clinic_is_seeded_in_its_own_language_with_its_countrys_breeds(): void
    {
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('count')->with('species')->andReturn(0);
        $species = [];
        $records->shouldReceive('insertWithNewId')->with('species', Mockery::on(function ($row) use (&$species) {
            $species[] = $row;

            return true;
        }))->andReturn('S001');
        $breeds = [];
        $records->shouldReceive('insertWithNewId')->with('breeds', Mockery::on(function ($row) use (&$breeds) {
            $breeds[] = $row['name'];

            return true;
        }))->andReturn('B');

        $this->assertTrue((new ReferenceDataService($records))->seedSpeciesIfEmpty('es'));
        $this->assertSame(['name' => 'Perro', 'name_en' => 'Dog'], $species[0]);
        $this->assertContains('Galgo español', $breeds);
        $this->assertContains('Pastor alemán', $breeds);
        $this->assertNotContains('Sabueso cretense', $breeds);
        $this->assertNotContains('Cane Corso', $breeds);
    }

    public function test_every_name_is_given_in_all_four_languages(): void
    {
        foreach (ReferenceDataService::data() as [$names, $breeds]) {
            $this->assertCount(4, array_filter($names, 'is_string'), $names[1]);
            foreach ($breeds as $breed) {
                $this->assertCount(4, array_filter(array_slice($breed, 0, 4), fn ($n) => is_string($n) && $n !== ''), $breed[1]);
                if (isset($breed[4])) {
                    $this->assertSame([], array_diff($breed[4], ReferenceDataService::LANGS), $breed[1]);
                }
            }
        }
    }

    public function test_inserts_every_species_with_its_breeds(): void
    {
        $data = ReferenceDataService::data();
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('count')->with('species')->andReturn(0);
        $speciesIds = [];
        $records->shouldReceive('insertWithNewId')->with('species', Mockery::on(fn ($row) => isset($row['name'], $row['name_en'])))
            ->times(count($data))->andReturnUsing(function () use (&$speciesIds) {
                return $speciesIds[] = 'S'.str_pad((string) (count($speciesIds) + 1), 3, '0', STR_PAD_LEFT);
            });
        $breedRows = [];
        $records->shouldReceive('insertWithNewId')->with('breeds', Mockery::on(function ($row) use (&$breedRows) {
            $breedRows[] = $row;

            return true;
        }))->andReturn('B');

        $this->assertTrue((new ReferenceDataService($records))->seedSpeciesIfEmpty());
        $greek = array_sum(array_map(fn ($s) => count(array_filter($s[1], fn ($b) => ReferenceDataService::startsWith($b, 'el'))), $data));
        $this->assertCount($greek, $breedRows);
        $this->assertSame(['species_id' => 'S001', 'name' => 'Ημίαιμο', 'name_en' => 'Mixed'], $breedRows[0]); // first dog breed
    }
}
