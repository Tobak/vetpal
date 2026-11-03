<?php

namespace App\Services;

use App\Repositories\RecordRepository;

/** A clinic's starting data: the predefined species and breeds, and its first room. */
class ReferenceDataService
{
    public function __construct(private RecordRepository $records) {}

    /**
     * Load what a new clinic starts with; false if it already had all of it.
     *
     * The two halves are asked apart on purpose: a clinic that already has
     * species may still have no room — every one opened before rooms existed
     * (see the 2026_11_02_000002 migration) — and an appointment can't be
     * booked without one.
     */
    public function seedIfEmpty(): bool
    {
        $room = $this->seedRoomIfEmpty();

        return $this->seedSpeciesIfEmpty() || $room;
    }

    /** Load database/data/reference_data.php when the species table is empty; false if skipped. */
    public function seedSpeciesIfEmpty(): bool
    {
        if ($this->records->count('species') > 0) {
            return false;
        }
        foreach (require database_path('data/reference_data.php') as [$name, $nameEn, $breeds]) {
            $speciesId = $this->records->insertWithNewId('species', ['name' => $name, 'name_en' => $nameEn]);
            foreach ($breeds as [$breedName, $breedNameEn]) {
                $this->records->insertWithNewId('breeds', ['species_id' => $speciesId, 'name' => $breedName, 'name_en' => $breedNameEn]);
            }
        }

        return true;
    }

    /**
     * The one room every clinic starts with; false if it has one already.
     *
     * Named in the language the account was opened in and never translated
     * again: it is the clinic's own record, which it may rename to
     * «Χειρουργείο» like any other.
     */
    public function seedRoomIfEmpty(): bool
    {
        if ($this->records->count('rooms') > 0) {
            return false;
        }
        $this->records->insertWithNewId('rooms', ['name' => __('Room 1')]);

        return true;
    }
}
