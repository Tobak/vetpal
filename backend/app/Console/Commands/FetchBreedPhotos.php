<?php

namespace App\Console\Commands;

use App\Services\BreedPhotoService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** php artisan vetpal:breed-photos [--replace] [--user=email] — see App\Services\BreedPhotoService. For one user's patients (the first one's by default). */
class FetchBreedPhotos extends Command
{
    use ForClinicUser;

    protected $signature = 'vetpal:breed-photos {--replace : also replace photos patients already have}
        {--user= : the email of the user whose patients get photos (default: the first user)}';

    protected $description = 'Give patients a sample photo of their species and breed from Wikimedia Commons';

    public function handle(BreedPhotoService $photos): int
    {
        $user = $this->clinicUser();
        if (! $user) {
            return self::FAILURE;
        }
        $added = 0;
        foreach (Tenant::act($user->id, fn () => $photos->fill((bool) $this->option('replace'))) as $r) {
            $this->line(sprintf('  %-6s %-30s %s%s', $r['patient'], $r['breed'], $r['result'], $r['file'] ? '  ('.$r['file'].')' : ''));
            $added += $r['result'] === 'photo added' ? 1 : 0;
        }
        $this->info("$added photos added.");

        return self::SUCCESS;
    }
}
