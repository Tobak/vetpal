<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A record was deleted, with what cascaded from it; $files are the stored files of attachments deleted with it,
 * $before the deleted row itself for tables that need it ('moves_stock').
 */
class RecordDeleted
{
    use Dispatchable;

    /**
     * $name is what the record was called to a person, read before it went
     * (RecordRepository::nameOf), for the activity log [342]: once a record is
     * deleted there is nothing left to name it by.
     */
    public function __construct(public readonly string $table, public readonly string $id, public readonly array $files = [],
        public readonly array $before = [], public readonly ?string $name = null) {}
}
