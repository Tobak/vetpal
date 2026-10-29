<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A record was created or updated (through the API or an import). $before is
 * the stored row before an update, for the tables whose listeners compare
 * against it ('moves_stock', 'notify' => 'retell'); empty for a new record and
 * for other tables.
 *
 * $bulk says this is one row of an import rather than one record someone
 * saved. Everything a save sets off still happens — stock still moves, a
 * reminder's occurrences are still made — but nothing that would write to the
 * outside world row by row does: a file of five hundred owners would send
 * five hundred confirmation messages inside one request
 * (App\Listeners\SendEmailConfirmation).
 */
class RecordSaved
{
    use Dispatchable;

    public function __construct(
        public readonly string $table,
        public readonly string $id,
        public readonly array $before = [],
        public readonly bool $bulk = false,
    ) {}
}
