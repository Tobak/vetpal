<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Listeners\AdjustStock;
use App\Services\StockService;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class AdjustStockTest extends TestCase
{
    public function test_only_tables_that_move_stock_are_passed_on(): void
    {
        $service = Mockery::mock(StockService::class);
        $service->shouldReceive('saved')->once()->with('stock_usage', 'U001', ['quantity' => 2]);
        $service->shouldReceive('deleted')->once()->with('stock_batches', ['quantity' => 4]);
        $listener = new AdjustStock($service);

        $listener->handleSaved(new RecordSaved('stock_usage', 'U001', ['quantity' => 2]));
        $listener->handleSaved(new RecordSaved('products', 'M001'));
        $listener->handleDeleted(new RecordDeleted('stock_batches', 'L001', [], ['quantity' => 4]));
        $listener->handleDeleted(new RecordDeleted('stock_batches', 'L002')); // no row: nothing known to move
        $listener->handleDeleted(new RecordDeleted('patients', 'P001', [], ['x' => 1]));
    }

    public function test_is_registered_for_both_events(): void
    {
        Event::fake();
        Event::assertListening(RecordSaved::class, AdjustStock::class.'@handleSaved');
        Event::assertListening(RecordDeleted::class, AdjustStock::class.'@handleDeleted');
    }
}
