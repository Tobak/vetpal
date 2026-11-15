<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Listeners\StampValidity;
use App\Services\PrescriptionService;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class StampValidityTest extends TestCase
{
    public function test_only_a_prescription_or_one_of_its_medicines_is_passed_on(): void
    {
        $service = Mockery::mock(PrescriptionService::class);
        $service->shouldReceive('restamp')->once()->with('prescriptions', 'Q001', []);
        // The row as it was comes with it, so a medicine moved from one
        // prescription to another leaves both to be worked out.
        $service->shouldReceive('restamp')->once()->with('prescription_items', 'N001', ['prescription_id' => 'Q009']);
        $listener = new StampValidity($service);

        $listener->handleSaved(new RecordSaved('prescriptions', 'Q001'));
        $listener->handleSaved(new RecordSaved('prescription_items', 'N001', ['prescription_id' => 'Q009']));
        $listener->handleSaved(new RecordSaved('medications', 'T001'));
        $listener->handleSaved(new RecordSaved('patients', 'P001'));
    }

    public function test_a_deleted_medicine_restamps_its_prescription_and_a_deleted_prescription_nothing(): void
    {
        $service = Mockery::mock(PrescriptionService::class);
        $service->shouldReceive('restamp')->once()->with('prescription_items', 'N001', ['prescription_id' => 'Q001']);

        $listener = new StampValidity($service);
        $listener->handleDeleted(new RecordDeleted('prescription_items', 'N001', [], ['prescription_id' => 'Q001']));
        // No row to read the prescription off: nothing known to work out.
        $listener->handleDeleted(new RecordDeleted('prescription_items', 'N002'));
        // The prescription itself has gone; there is no date left to write.
        $listener->handleDeleted(new RecordDeleted('prescriptions', 'Q001', [], ['issued_on' => '2026-11-15']));
        $listener->handleDeleted(new RecordDeleted('patients', 'P001', [], ['name' => 'Λούνα']));
    }

    /** An imported row is dated too: this is arithmetic in our own database, not a message out of it. */
    public function test_an_imported_row_is_not_skipped(): void
    {
        $service = Mockery::mock(PrescriptionService::class);
        $service->shouldReceive('restamp')->once()->with('prescription_items', 'N001', []);

        (new StampValidity($service))->handleSaved(new RecordSaved('prescription_items', 'N001', [], bulk: true));
    }

    public function test_is_registered_for_both_events(): void
    {
        Event::fake();
        Event::assertListening(RecordSaved::class, StampValidity::class.'@handleSaved');
        Event::assertListening(RecordDeleted::class, StampValidity::class.'@handleDeleted');
    }
}
