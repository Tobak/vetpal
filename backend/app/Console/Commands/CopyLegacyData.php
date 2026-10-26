<?php

namespace App\Console\Commands;

use App\Services\LegacyCopyService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** php artisan vetpal:copy-legacy [--user=email] — see App\Services\LegacyCopyService. Into one user's clinic (the first one's by default). */
class CopyLegacyData extends Command
{
    use ForClinicUser;

    protected $signature = 'vetpal:copy-legacy {--user= : the email of the user whose clinic gets the records (default: the first user)}';

    protected $description = 'Copy all records from the original VetPal database';

    public function handle(LegacyCopyService $copier): int
    {
        $user = $this->clinicUser();
        if (! $user) {
            return self::FAILURE;
        }
        $this->line("Into the clinic of $user->email:");
        foreach (Tenant::act($user->id, fn () => $copier->copyAll()) as $table => $r) {
            $this->line(sprintf('  %-18s %4d copied, %4d now in database', $table, $r['copied'], $r['total']));
        }
        $this->info('Done.');

        return self::SUCCESS;
    }
}
