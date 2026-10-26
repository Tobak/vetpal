<?php

namespace App\Repositories;

use App\Support\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;

/** The queries behind merging reference records (App\Services\MergeService). */
class MergeRepository
{
    public function find(string $table, string $pk, string $id): ?array
    {
        $row = Tenant::table($table)->where($pk, $id)->first();

        return $row ? (array) $row : null;
    }

    public function count(string $table, string $column, string $value): int
    {
        return Tenant::table($table)->where($column, $value)->count();
    }

    /** Point every link $column = $from at $to instead. */
    public function relink(string $table, string $column, string $from, string $to): int
    {
        return Tenant::table($table)->where($column, $from)->update([$column => $to]);
    }

    /** A species' breeds: [breed_id, name, name_en]. */
    public function breedsOf(string $speciesId): array
    {
        return Tenant::table('breeds')->where('species_id', $speciesId)->orderBy('breed_id')
            ->get(['breed_id', 'name', 'name_en'])->map(fn ($b) => (array) $b)->all();
    }

    /** The breed of $speciesId with this Greek or English name (the collation ignores case and accents), if any. */
    public function breedNamed(string $speciesId, string $name, ?string $nameEn): ?string
    {
        $id = Tenant::table('breeds')->where('species_id', $speciesId)
            ->where(fn ($q) => $nameEn ? $q->where('name', $name)->orWhere('name_en', $nameEn) : $q->where('name', $name))
            ->orderBy('breed_id')->value('breed_id');

        return $id === null ? null : (string) $id;
    }

    public function delete(string $table, string $pk, string $id): void
    {
        Tenant::table($table)->where($pk, $id)->delete();
    }

    public function transaction(Closure $work): mixed
    {
        return DB::transaction($work);
    }
}
