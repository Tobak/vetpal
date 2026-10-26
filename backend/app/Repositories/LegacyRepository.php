<?php

namespace App\Repositories;

use Closure;
use Illuminate\Support\Facades\DB;

/** Read-only access to the original VetPal database (the 'legacy' connection). */
class LegacyRepository
{
    /** Tables added after the original app (reminders) don't exist there. */
    public function hasTable(string $table): bool
    {
        return DB::connection('legacy')->getSchemaBuilder()->hasTable($table);
    }

    /** Which of $columns the original database's $table has (columns added since are missing). */
    public function existingColumns(string $table, array $columns): array
    {
        return array_values(array_intersect($columns, DB::connection('legacy')->getSchemaBuilder()->getColumnListing($table)));
    }

    /**
     * Pass the given columns of every row to $each, in chunks of $size,
     * ordered by $orderBy.
     *
     * @param  Closure(array<int, array<string, mixed>>): void  $each
     */
    public function eachChunk(string $table, array $columns, string $orderBy, int $size, Closure $each): void
    {
        DB::connection('legacy')->table($table)->select($columns)->orderBy($orderBy)
            ->chunk($size, fn ($rows) => $each($rows->map(fn ($r) => (array) $r)->all()));
    }
}
