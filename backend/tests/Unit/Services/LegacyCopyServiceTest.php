<?php

namespace Tests\Unit\Services;

use App\Repositories\LegacyRepository;
use App\Repositories\RecordRepository;
use App\Services\LegacyCopyService;
use App\Support\Registry;
use Closure;
use Mockery;
use Tests\TestCase;

class LegacyCopyServiceTest extends TestCase
{
    public function test_copies_every_table_parents_first_in_transactions(): void
    {
        $legacy = Mockery::mock(LegacyRepository::class);
        $records = Mockery::mock(RecordRepository::class);
        $order = [];

        $legacy->shouldReceive('existingColumns')->andReturnUsing(fn ($table, $columns) => $columns);
        $legacy->shouldReceive('hasTable')->andReturnUsing(fn ($table) => $table !== 'reminders'); // added after the original app
        $records->shouldReceive('transaction')->times(count(Registry::TABLES) - 1)->andReturnUsing(fn (Closure $work) => $work());
        $legacy->shouldReceive('eachChunk')->andReturnUsing(function ($table, $columns, $orderBy, $size, Closure $each) use (&$order) {
            $order[] = $table;
            $this->assertSame(array_keys(Registry::get($table)['fields']), $columns);
            $this->assertSame(Registry::get($table)['pk'], $orderBy);
            if ($table === 'owners') {
                $each([['owner_id' => 'O001'], ['owner_id' => 'O002']]);
                $each([['owner_id' => 'O003']]);
            }
        });
        $records->shouldReceive('upsertMany')->twice()->with('owners', Mockery::type('array'));
        $records->shouldReceive('count')->andReturn(7);

        $result = (new LegacyCopyService($legacy, $records))->copyAll();
        $this->assertSame(array_values(array_diff(array_keys(Registry::TABLES), ['reminders'])), $order);
        $this->assertArrayNotHasKey('reminders', $result);
        $this->assertSame(['copied' => 3, 'total' => 7], $result['owners']);
        $this->assertSame(['copied' => 0, 'total' => 7], $result['patients']);
    }
}
