<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * php artisan vetpal:admin email [--name=] — make an account an administrator (creating it if
 * needed: the password is asked for, never passed on the command line or kept anywhere else).
 * An administrator manages the accounts and reads the messages; they have no clinic of their own.
 */
class MakeAdmin extends Command
{
    protected $signature = 'vetpal:admin {email : the administrator\'s email} {--name=Administrator : the name, for a new account}';

    protected $description = 'Make an account an administrator (create it if it does not exist)';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();
        if (! $user) {
            $password = (string) $this->secret('Password for the new administrator');
            if (mb_strlen($password) < 8) {
                $this->error('The password needs at least 8 characters.');

                return self::FAILURE;
            }
            $user = User::create(['name' => (string) $this->option('name'), 'email' => $email, 'password' => $password]);
        }
        $user->is_admin = true;
        $user->active = true;
        $user->save();
        $this->info("$email is an administrator.");

        return self::SUCCESS;
    }
}
