<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Login accounts. (Checking a password during login is done by Laravel's auth guard.) */
class UserRepository
{
    public function existsByEmail(string $email): bool
    {
        return User::where('email', $email)->exists();
    }

    /** The password is hashed by the model's 'hashed' cast. */
    public function create(string $name, string $email, string $password): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => $password]);
    }

    /** Save changed values (a password is hashed by the model's cast). */
    public function update(User $user, array $values): void
    {
        $user->fill($values)->save();
    }

    /** End the user's sessions in other browsers (stored in the database), keeping $keep. Returns how many. */
    public function endOtherSessions(int $userId, string $keep): int
    {
        return DB::table('sessions')->where('user_id', $userId)->where('id', '!=', $keep)->delete();
    }

    /** The user with this email, or with no email the first user (the one VetPal was set up with). */
    public function byEmailOrFirst(?string $email): ?User
    {
        return $email !== null ? User::where('email', $email)->first() : User::query()->orderBy('id')->first();
    }
}
