<?php

namespace App\Repositories;

use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Remembered column matchings, and finding records by name for imports. */
class ImportRepository
{
    /** The matching remembered for files with these columns, per table: [table => [name, mapping]]. */
    public function mappingsFor(string $signature): array
    {
        $out = [];
        foreach (Tenant::table('import_mappings')->where('signature', $signature)->orderByDesc('updated_at')->get() as $r) {
            $out[$r->table_name] ??= ['name' => $r->name, 'mapping' => json_decode($r->mapping, true)];
        }

        return $out;
    }

    public function saveMapping(string $name, string $table, string $signature, array $mapping): void
    {
        DB::table('import_mappings')->updateOrInsert(
            ['user_id' => Tenant::id(), 'signature' => $signature, 'table_name' => $table],
            ['name' => $name, 'mapping' => json_encode($mapping, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * IDs of the records of $table named $name (its display column; the
     * collation ignores case and accents), at most 2 — enough to tell
     * "one" from "several". With $parentName, only those whose linked
     * record (option_with: a patient's owner) has that name.
     */
    public function idsByName(string $table, string $name, ?string $parentName = null): array
    {
        $m = Registry::get($table);
        $query = Tenant::table($table)->where($m['display'], $name);
        if ($parentName !== null && isset($m['option_with'])) {
            // "Λούνα" of "Μαρία Παπαδοπούλου": only records whose parent (a patient's owner) has that name.
            $ref = $m['fields'][$m['option_with']]['ref'];
            $parent = Registry::get($ref);
            $query->whereIn($m['option_with'], Tenant::table($ref)->where($parent['display'], $parentName)->select($parent['pk']));
        }

        return $query->limit(2)->pluck($m['pk'])->map(fn ($v) => (string) $v)->all();
    }

    /**
     * IDs of the records of $table with these values ($equal: all of them;
     * $anyOf: at least one, when given), at most 2. Text compares ignoring
     * case and accents (the collation).
     *
     * @param  array<string, string>  $equal
     * @param  array<string, string>  $anyOf
     * @return string[]
     */
    public function idsWhere(string $table, array $equal, array $anyOf = []): array
    {
        $query = Tenant::table($table)->where($equal);
        if ($anyOf) {
            $query->where(function ($q) use ($anyOf) {
                foreach ($anyOf as $column => $value) {
                    $q->orWhere($column, $value);
                }
            });
        }

        return $query->limit(2)->pluck(Registry::get($table)['pk'])->map(fn ($v) => (string) $v)->all();
    }
}
