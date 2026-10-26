<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Repositories\RecordRepository;
use App\Services\RecordService;
use App\Services\VisitService;
use Closure;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class VisitServiceTest extends TestCase
{
    private MockInterface&RecordService $records;

    private MockInterface&RecordRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->records = Mockery::mock(RecordService::class);
        $this->repo = Mockery::mock(RecordRepository::class);
        $this->repo->shouldReceive('transaction')->andReturnUsing(fn (Closure $work) => $work());
    }

    public function test_updates_known_rows_adds_new_ones_and_deletes_the_rest_with_only_usage_fields(): void
    {
        $this->records->shouldReceive('update')->once()->with('clinical_history', 'H001', ['visit_date' => '2026-10-20']);
        $this->repo->shouldReceive('pluckWhereIn')->with('stock_usage', 'record_id', ['H001'], 'usage_id')->andReturn(['U001', 'U002']);
        $this->records->shouldReceive('update')->once()->with('stock_usage', 'U001', ['record_id' => 'H001', 'product_id' => 'M001', 'quantity' => '2']);
        $this->records->shouldReceive('create')->once()->with('stock_usage', ['record_id' => 'H001', 'product_id' => 'M002', 'quantity' => '1']);
        $this->records->shouldReceive('delete')->once()->with('stock_usage', 'U002');
        $this->repo->shouldReceive('find')->with('clinical_history', 'H001')->andReturn(['record_id' => 'H001']);

        $saved = (new VisitService($this->records, $this->repo))->save('H001', ['visit_date' => '2026-10-20'], [
            ['usage_id' => 'U001', 'product_id' => 'M001', 'quantity' => '2', 'record_id' => 'H999'], // can't move to another visit
            ['product_id' => 'M002', 'quantity' => '1', 'stock' => '99'],
            'not a row',
        ]);
        $this->assertSame(['id' => 'H001', 'data' => ['record_id' => 'H001']], $saved);
    }

    public function test_row_errors_are_numbered_and_thrown_together(): void
    {
        $this->records->shouldReceive('create')->with('clinical_history', [])->andReturn(['id' => 'H002', 'data' => []]);
        $this->repo->shouldReceive('pluckWhereIn')->andReturn([]);
        $this->records->shouldReceive('create')->with('stock_usage', Mockery::any())
            ->andThrowExceptions([new RecordException(['Bad']), new RecordException(['Worse', 'Worst'])]);

        try {
            (new VisitService($this->records, $this->repo))->save(null, [], [['quantity' => 'x'], ['quantity' => 'y']]);
            $this->fail('no exception');
        } catch (RecordException $e) {
            $this->assertSame(['Material 1: Bad', 'Material 2: Worse', 'Material 2: Worst'], $e->errors);
        }
    }
}
