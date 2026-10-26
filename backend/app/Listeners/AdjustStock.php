<?php

namespace App\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Services\StockService;
use App\Support\Registry;

/** A saved or deleted batch or use of a material moves its stock. */
class AdjustStock
{
    public function __construct(private StockService $stock) {}

    public function handleSaved(RecordSaved $event): void
    {
        if (! empty(Registry::get($event->table)['moves_stock'])) {
            $this->stock->saved($event->table, $event->id, $event->before);
        }
    }

    public function handleDeleted(RecordDeleted $event): void
    {
        if (! empty(Registry::get($event->table)['moves_stock']) && $event->before) {
            $this->stock->deleted($event->table, $event->before);
        }
    }
}
