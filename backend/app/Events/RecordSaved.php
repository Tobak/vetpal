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
 *
 * $created says the record is **new**, which an empty $before cannot: that is
 * also what a table nobody compares against looks like. A listener that acts
 * on a record appearing and not on every later save of it needs the
 * difference — a reminder's occurrences are thrown away and remade on every
 * save, so telling its owner about it a second time would be telling them
 * about nothing (App\Listeners\PushToOwner).
 */
class RecordSaved
{
    use Dispatchable;

    public function __construct(
        public readonly string $table,
        public readonly string $id,
        public readonly array $before = [],
        public readonly bool $bulk = false,
        public readonly bool $created = false,
    ) {}
}
