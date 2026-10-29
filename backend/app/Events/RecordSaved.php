<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A record was created or updated (through the API or a CSV import). $before is
 * the stored row before an update, for the tables whose listeners compare
 * against it ('moves_stock', 'notify' => 'retell'); empty for a new record and
 * for other tables.
 */
class RecordSaved
{
    use Dispatchable;

    public function __construct(public readonly string $table, public readonly string $id, public readonly array $before = []) {}
}
