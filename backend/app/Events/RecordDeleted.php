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

    public function __construct(public readonly string $table, public readonly string $id, public readonly array $files = [],
        public readonly array $before = []) {}
}
