<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Listeners\AdjustLedger;
use App\Services\LedgerService;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class AdjustLedgerTest extends TestCase
{
    public function test_only_tables_that_change_the_books_are_passed_on(): void
    {
        $service = Mockery::mock(LedgerService::class);
        $service->shouldReceive('saved')->once()->with('charges', 'G001', ['price' => '30.00']);
        $service->shouldReceive('saved')->once()->with('payments', 'K001', []);
        $service->shouldReceive('saved')->once()->with('stock_batches', 'L001', []);
        $service->shouldReceive('deleted')->once()->with('payments', ['amount' => '40.00']);
        $listener = new AdjustLedger($service);

        $listener->handleSaved(new RecordSaved('charges', 'G001', ['price' => '30.00']));
        $listener->handleSaved(new RecordSaved('payments', 'K001'));
        $listener->handleSaved(new RecordSaved('stock_batches', 'L001'));
        $listener->handleSaved(new RecordSaved('ledger_entries', 'E001'));   // typed by hand: nothing to work out
        $listener->handleSaved(new RecordSaved('patients', 'P001'));
        $listener->handleDeleted(new RecordDeleted('payments', 'K001', [], ['amount' => '40.00']));
        $listener->handleDeleted(new RecordDeleted('payments', 'K002'));     // no row: nothing known to undo
        $listener->handleDeleted(new RecordDeleted('owners', 'O001', [], ['x' => 1]));
    }

    /** An imported row still gets its bill: a rollup writes nowhere but our own database. */
    public function test_an_imported_row_is_not_skipped(): void
    {
        $service = Mockery::mock(LedgerService::class);
        $service->shouldReceive('saved')->once()->with('charges', 'G001', []);

        (new AdjustLedger($service))->handleSaved(new RecordSaved('charges', 'G001', [], bulk: true));
    }

    public function test_is_registered_for_both_events(): void
    {
        Event::fake();
        Event::assertListening(RecordSaved::class, AdjustLedger::class.'@handleSaved');
        Event::assertListening(RecordDeleted::class, AdjustLedger::class.'@handleDeleted');
    }
}
