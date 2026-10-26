<?php

namespace App\Services;

use App\Repositories\LegacyRepository;
use App\Repositories\RecordRepository;
use App\Support\Registry;

/**
 * Copies every clinic record from the original VetPal database into this
 * app's database, parents first. Existing rows with the same ID are updated,
 * so it is safe to run again. The original database is only read; tables it
 * doesn't have (added since, like reminders) are skipped, and so are
 * columns it doesn't have (an owner's VAT number).
 */
class LegacyCopyService
{
    public function __construct(private LegacyRepository $legacy, private RecordRepository $records) {}

    /** @return array<string, array{copied: int, total: int}> per table */
    public function copyAll(): array
    {
        $result = [];
        foreach (Registry::TABLES as $table => $m) {
            if (! $this->legacy->hasTable($table)) {
                continue;
            }
            $copied = 0;
            $this->records->transaction(function () use ($table, $m, &$copied) {
                $this->legacy->eachChunk($table, $this->legacy->existingColumns($table, array_keys($m['fields'])), $m['pk'], 500, function (array $rows) use ($table, &$copied) {
                    $this->records->upsertMany($table, $rows);
                    $copied += count($rows);
                });
            });
            $result[$table] = ['copied' => $copied, 'total' => $this->records->count($table)];
        }

        return $result;
    }
}
