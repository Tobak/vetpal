<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\VatNumberService;
use App\Support\Tenant;
use Illuminate\Database\Seeder;

/**
 * Sample ΑΦΜ for the first user's owners who have none (existing numbers are kept). Not part
 * of DatabaseSeeder: run it on demo data with
 * `php artisan db:seed --class=OwnerVatNumberSeeder`.
 */
class OwnerVatNumberSeeder extends Seeder
{
    public function run(VatNumberService $vatNumbers): void
    {
        $filled = Tenant::act((int) User::query()->min('id'), fn () => $vatNumbers->fillMissing());
        $this->command->info($filled.' owners given a VAT number.');
    }
}
