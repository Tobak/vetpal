<?php

namespace App\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Services\LedgerService;
use App\Support\Registry;

/**
 * Keep the books when a row they are made of is saved or deleted — a batch's
 * cost, a billed charge, a payment. Gated on the Registry's 'ledger' flag, as
 * App\Listeners\AdjustStock is gated on 'moves_stock', so the tables it
 * watches are named once, in the Registry, and not here.
 *
 * Laravel finds both handlers by their typed parameter; there is nothing to
 * register. An imported row ($event->bulk) is **not** skipped: a rollup is
 * bookkeeping inside our own database, not a message to the outside world, and
 * an imported visit deserves its bill like any other.
 */
class AdjustLedger
{
    public function __construct(private LedgerService $ledger) {}

    public function handleSaved(RecordSaved $event): void
    {
        if (! empty(Registry::get($event->table)['ledger'])) {
            $this->ledger->saved($event->table, $event->id, $event->before);
        }
    }

    public function handleDeleted(RecordDeleted $event): void
    {
        if (! empty(Registry::get($event->table)['ledger']) && $event->before) {
            $this->ledger->deleted($event->table, $event->before);
        }
    }
}
