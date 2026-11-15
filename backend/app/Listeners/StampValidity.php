<?php

namespace App\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Services\PrescriptionService;
use App\Support\Registry;

/**
 * How long a prescription is good for, worked out again whenever it or one of
 * its medicines is saved or deleted. Gated on the Registry's 'validity' flag,
 * as App\Listeners\AdjustLedger is gated on 'ledger', so the tables it watches
 * are named once — in the Registry — and not here.
 *
 * The date is the law's and not the clinic's (five days for an antimicrobial,
 * three weeks otherwise), so it has to be right however the row was written:
 * the prescription's own card, the generic API, or an import. Writing it here
 * rather than in the card's endpoint is what makes that true.
 *
 * An imported row ($event->bulk) is **not** skipped: this is a date worked out
 * inside our own database, not a message to the outside world.
 */
class StampValidity
{
    public function __construct(private PrescriptionService $prescriptions) {}

    public function handleSaved(RecordSaved $event): void
    {
        if (! empty(Registry::get($event->table)['validity'])) {
            $this->prescriptions->restamp($event->table, $event->id, $event->before);
        }
    }

    public function handleDeleted(RecordDeleted $event): void
    {
        // A deleted prescription has no validity to write; a deleted medicine
        // leaves one that may now be three weeks instead of five days, and the
        // row as it was is what says which prescription that is.
        if ($event->table === 'prescription_items' && $event->before) {
            $this->prescriptions->restamp($event->table, $event->id, $event->before);
        }
    }
}
