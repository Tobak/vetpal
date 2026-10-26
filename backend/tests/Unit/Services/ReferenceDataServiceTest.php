<?php

namespace Tests\Unit\Services;

use App\Repositories\RecordRepository;
use App\Services\ReferenceDataService;
use Mockery;
use Tests\TestCase;

class ReferenceDataServiceTest extends TestCase
{
    public function test_skips_when_species_exist(): void
    {
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('count')->with('species')->andReturn(3);
        $records->shouldNotReceive('insertWithNewId');
        $this->assertFalse((new ReferenceDataService($records))->seedIfEmpty());
    }

    public function test_inserts_every_species_with_its_breeds(): void
    {
        $data = require database_path('data/reference_data.php');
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

        $this->assertTrue((new ReferenceDataService($records))->seedIfEmpty());
        $this->assertCount(array_sum(array_map(fn ($s) => count($s[2]), $data)), $breedRows);
        $this->assertSame(['species_id' => 'S001', 'name' => 'Ημίαιμο', 'name_en' => 'Mixed'], $breedRows[0]); // first dog breed
    }
}
