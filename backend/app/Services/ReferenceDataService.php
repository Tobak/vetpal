<?php

namespace App\Services;

use App\Repositories\RecordRepository;

/** The predefined species and breeds (Greek + English names). */
class ReferenceDataService
{
    public function __construct(private RecordRepository $records) {}

    /** Load database/data/reference_data.php when the species table is empty; false if skipped. */
    public function seedIfEmpty(): bool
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
}
