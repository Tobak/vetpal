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

    /**
     * Someone invited into an existing clinic (App\Services\ClinicUserService).
     * clinic_id is not fillable — it decides what the account can see, so it
     * is never taken from anything a request could carry — and the clinic's
     * language is theirs to start with, the app being in it already.
     */
    public function createForClinic(int $clinicId, string $name, string $email, string $password, ?string $locale): User
    {
        $user = new User(['name' => $name, 'email' => $email, 'password' => $password, 'locale' => $locale]);
        $user->clinic_id = $clinicId;
        $user->save();

        return $user;
    }

    /** The colleagues working in this clinic, the owner aside. */
    public function peopleOf(int $clinicId): array
    {
        return User::where('clinic_id', $clinicId)
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'email', 'created_at'])->all();
    }

    /** One of this clinic's colleagues, by id — never the owner, and never another clinic's. */
    public function personOf(int $clinicId, int $id): ?User
    {
        return User::where('clinic_id', $clinicId)->where('id', $id)->first();
    }

    /** Every session of this clinic's people, the owner's included: used when an account is closed. */
    public function endClinicSessions(int $clinicId): int
    {
        $ids = User::where('clinic_id', $clinicId)->pluck('id')->all();

        return DB::table('sessions')->whereIn('user_id', [$clinicId, ...$ids])->delete();
    }

    /** Sign one person out everywhere, at once — what removing them from a clinic has to do. */
    public function endSessionsOf(int $userId): int
    {
        return DB::table('sessions')->where('user_id', $userId)->delete();
    }

    /**
     * Save changed values (a password is hashed by the model's cast). An email
     * is given to an account when it is created and never changed afterwards:
     * it is what the account signs in with, so it is dropped here — no caller,
     * now or later, can change it by passing it along.
     */
    public function update(User $user, array $values): void
    {
        unset($values['email']);
        $user->fill($values)->save();
    }

    /**
     * The space the clinic has bought: the allowance and the blocks charged
     * for, which only ever move together. Not mass assignable
     * (User::$fillable), like plan and active, so they are set here.
     */
    public function setBoughtSpace(User $user, int $bytes, int $blocks): void
    {
        $user->storage_limit = $bytes;
        $user->paid_blocks = $blocks;
        $user->save();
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
