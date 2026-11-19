<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Repositories\MergeRepository;
use App\Support\Registry;

/**
 * Merging duplicate reference records ("Σκυλί" into "Σκύλος", "Labrador"
 * into "Λαμπραντόρ", one «Αίθουσα 1» into another): everything that links to
 * the one now links to the other, and the one is deleted.
 *
 * - A breed merges only into a breed of the same species (a patient's breed
 *   must be of its species).
 * - Rooms merge generically, their appointments moving over. The clinic's
 *   first room is not merged **away**, though: a merge deletes the record it
 *   is merging, and that one is kept ('keep_first'). Merging another room into
 *   it is the normal way round and is what the box offers.
 * - A species takes its breeds along: a breed the other species already has
 *   (same Greek or English name) is merged into it, the rest move over.
 */
class MergeService
{
    /** What can be merged: the reference lists. */
    public const TABLES = ['species', 'breeds', 'rooms'];

    public function __construct(private MergeRepository $merge, private RecordService $records) {}

    /**
     * What merging would do, one line each for the confirmation
     * («3 ασθενείς θα συνδεθούν με «Σκύλος»»…).
     *
     * @return array{from: string, into: string, details: string[]}
     *
     * @throws RecordException 404 unknown, 422 not allowed
     */
    public function preview(string $table, string $id, string $into): array
    {
        [$from, $to] = $this->pair($table, $id, $into);
        $details = [];
        foreach ($this->links($table) as [$linking, $column]) {
            if ($linking === 'breeds') {
                continue; // a species' breeds: below
            }
            if ($n = $this->merge->count($linking, $column, $id)) {
                $details[] = __(':count :table will be linked to «:name».', ['count' => $n, 'table' => mb_strtolower(Registry::tableLabel($linking)), 'name' => $to['name']]);
            }
        }
        if ($table === 'species') {
            [$moved, $merged] = $this->breedPlan($id, $into);
            if ($moved) {
                $details[] = __('Breeds moved to «:name»: :list', ['name' => $to['name'], 'list' => implode(', ', array_column($moved, 'name'))]);
            }
            foreach ($merged as [$breed, $intoBreed]) {
                $details[] = __('«:breed» merged into «:into»', ['breed' => $breed['name'], 'into' => $intoBreed]);
            }
        }
        $details[] = __('«:name» will be deleted.', ['name' => $from['name']]);

        return ['from' => $from['name'], 'into' => $to['name'], 'details' => $details];
    }

    /**
     * Merge $id into $into.
     *
     * @return array{message: string, id: string}
     *
     * @throws RecordException 404 unknown, 422 not allowed
     */
    public function merge(string $table, string $id, string $into): array
    {
        [$from, $to] = $this->pair($table, $id, $into);
        $pk = Registry::TABLES[$table]['pk'];
        $this->merge->transaction(function () use ($table, $id, $into, $pk) {
            if ($table === 'species') {
                [$moved, $merged] = $this->breedPlan($id, $into);
                foreach ($merged as [$breed, , $intoId]) {
                    $this->merge->relink('patients', 'breed_id', $breed['breed_id'], $intoId);
                    $this->merge->delete('breeds', 'breed_id', $breed['breed_id']);
                }
                // The rest of its breeds move over (with the patients' species, below).
                $this->merge->relink('breeds', 'species_id', $id, $into);
            }
            foreach ($this->links($table) as [$linking, $column]) {
                $this->merge->relink($linking, $column, $id, $into);
            }
            $this->merge->delete($table, $pk, $id);
        });
        Acted::dispatch('merged', $table, $into, (string) $to['name'], (string) $from['name']);

        return ['message' => __('«:from» was merged into «:into».', ['from' => $from['name'], 'into' => $to['name']]), 'id' => $into];
    }

    /**
     * Both records, after the checks.
     *
     * @return array{0: array, 1: array}
     */
    private function pair(string $table, string $id, string $into): array
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new RecordException([__('Record not found.')], 404);
        }
        $pk = Registry::TABLES[$table]['pk'];
        $from = $this->merge->find($table, $pk, $id);
        $to = $into === '' ? null : $this->merge->find($table, $pk, $into);
        if (! $from || ! $to) {
            throw new RecordException([__('Record not found.')], 404);
        }
        if ($id === $into) {
            throw new RecordException([__('Choose another record to merge into.')]);
        }
        if ($table === 'breeds' && $from['species_id'] !== $to['species_id']) {
            throw new RecordException([__('Only breeds of the same species can be merged.')]);
        }
        // Merging deletes the record being merged, and a 'keep_first' list keeps
        // that one — so it is refused here as the delete refuses it, and in
        // preview() too, which is where the clinic reads about it first. The
        // other way round is free: another room merges into it and is the one
        // that goes.
        $keep = Registry::get($table)['keep_first'] ?? null;
        if ($keep && $this->records->isKept($table, $id)) {
            throw new RecordException([__($keep['message'])]);
        }

        return [$from, $to];
    }

    /**
     * The fields in the Registry that link to $table: [[table, column]].
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function links(string $table): array
    {
        $out = [];
        foreach (Registry::TABLES as $name => $m) {
            foreach ($m['fields'] as $column => $f) {
                if (($f['ref'] ?? null) === $table) {
                    $out[] = [$name, $column];
                }
            }
        }

        return $out;
    }

    /**
     * A species' breeds when it merges into another: those moving over, and
     * those the other has already ([breed, the other's name, the other's id]).
     */
    private function breedPlan(string $id, string $into): array
    {
        $moved = [];
        $merged = [];
        foreach ($this->merge->breedsOf($id) as $breed) {
            $same = $this->merge->breedNamed($into, $breed['name'], $breed['name_en']);
            if ($same === null) {
                $moved[] = $breed;
            } else {
                $merged[] = [$breed, $this->merge->find('breeds', 'breed_id', $same)['name'], $same];
            }
        }

        return [$moved, $merged];
    }
}
