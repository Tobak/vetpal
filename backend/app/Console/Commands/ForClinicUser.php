<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Repositories\UserRepository;

/** A command working on one user's clinic: --user=email, or the first user. */
trait ForClinicUser
{
    private function clinicUser(): ?User
    {
        $email = $this->option('user');
        $user = app(UserRepository::class)->byEmailOrFirst($email ?: null);
        if (! $user) {
            $this->error($email ? "No user with the email $email." : 'There is no user yet.');
        }

        return $user;
    }
}
