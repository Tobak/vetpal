<?php

namespace Database\Seeders;

use App\Services\AuthService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database: the first login, with its own
     * reference species/breeds. Its password comes from ADMIN_PASSWORD in
     * .env, or is generated and printed once.
     */
    public function run(AuthService $auth): void
    {
        $email = config('app.admin_email');
        $generated = $auth->ensureAdmin($email, config('app.admin_password') ?: null);
        if ($generated !== null) {
            $this->command->warn("Created login $email with password: $generated  (change it after signing in)");
        }
    }
}
