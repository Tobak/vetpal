<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountService;
use App\Support\PasswordPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * php artisan vetpal:admin email [--name=] — make an account an administrator (creating it if
 * needed: the password is asked for, never passed on the command line or kept anywhere else).
 * An administrator manages the accounts and reads the messages; they have no clinic of their own.
 * They are put on the trial plan and stay there: we run VetPal rather than subscribe to it, and
 * the trial carries what Clinic does (plans.txt). Nothing is ever charged for it
 * (App\Services\BillingService).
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
            // The same policy as the app's own screens (App\Support\PasswordPolicy).
            $check = Validator::make(['password' => $password], ['password' => PasswordPolicy::rules($email, (string) $this->option('name'))]);
            if ($check->fails()) {
                $this->error((string) $check->errors()->first('password'));
                $this->line(PasswordPolicy::hint());

                return self::FAILURE;
            }
            $user = User::create(['name' => (string) $this->option('name'), 'email' => $email, 'password' => $password]);
        }
        // Not mass assignable (App\Models\User::$fillable): an administrator, active,
        // and on the trial plan it stays on.
        $user->forceFill(['is_admin' => true, 'active' => true, 'plan' => AccountService::TRIAL])->save();
        $this->info("$email is an administrator.");

        return self::SUCCESS;
    }
}
