<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\ReferenceDataService;
use App\Support\Tenant;
use Illuminate\Database\Seeder;

/** The predefined species and breeds (Greek + English names) for the first user, when they have none. */
class ReferenceDataSeeder extends Seeder
{
    public function run(ReferenceDataService $referenceData): void
    {
        $first = User::query()->min('id');
        if ($first === null) {
            $this->command->info('No user yet: their species and breeds are added when the account is created.');

            return;
        }
        if (! Tenant::act((int) $first, fn () => $referenceData->seedIfEmpty())) {
            $this->command->info('Species already present: reference data skipped.');
        }
    }
}
