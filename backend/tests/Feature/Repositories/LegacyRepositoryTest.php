<?php

namespace Tests\Feature\Repositories;

use App\Repositories\LegacyRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesLegacyDatabase;
use Tests\TestCase;

class LegacyRepositoryTest extends TestCase
{
    use RefreshDatabase, UsesLegacyDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLegacyDatabase();
    }

    public function test_knows_which_tables_the_original_database_has(): void
    {
        $this->assertTrue((new LegacyRepository)->hasTable('owners'));
        $this->assertFalse((new LegacyRepository)->hasTable('reminders'));
    }

    public function test_lists_only_the_columns_the_original_database_has(): void
    {
        $this->assertSame(['owner_id', 'name', 'phone'], (new LegacyRepository)->existingColumns('owners', ['owner_id', 'name', 'phone', 'vat_number']));
    }

    public function test_passes_every_row_in_chunks_as_arrays(): void
    {
        $this->insertLegacy('owners', array_map(fn ($i) => ['owner_id' => sprintf('O%03d', $i), 'name' => "Owner $i"], range(1, 5)));

        $chunks = [];
        (new LegacyRepository)->eachChunk('owners', ['owner_id', 'name'], 'owner_id', 2, function (array $rows) use (&$chunks) {
            $chunks[] = $rows;
        });

        $this->assertSame([2, 2, 1], array_map('count', $chunks));
        $this->assertSame(['owner_id' => 'O001', 'name' => 'Owner 1'], $chunks[0][0]);
        $this->assertSame('O005', $chunks[2][0]['owner_id']);
    }
}
