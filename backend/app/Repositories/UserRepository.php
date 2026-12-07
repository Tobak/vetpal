<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    public function createForClinic(int $clinicId, string $name, string $email, string $password, ?string $locale, ?string $vetId = null): User
    {
        $user = new User(['name' => $name, 'email' => $email, 'password' => $password, 'locale' => $locale]);
        $user->clinic_id = $clinicId;
        // Which vet they are [441]: who they are in the clinic, so set here like clinic_id and never filled.
        $user->veterinarian_id = $vetId;
        $user->save();

        return $user;
    }

    /** The colleagues working in this clinic, the owner aside. */
    public function peopleOf(int $clinicId): array
    {
        return User::where('clinic_id', $clinicId)
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'email', 'created_at', 'veterinarian_id'])->all();
    }

    /** Who signs in as this vet [441], the account holder included — at most one of the clinic's people. */
    public function byVet(int $clinicId, string $vetId): ?User
    {
        return $this->inClinic($clinicId)->where('veterinarian_id', $vetId)->orderBy('id')->first();
    }

    /** One of this clinic's people, the account holder included, by the address they sign in with. */
    public function memberByEmail(int $clinicId, string $email): ?User
    {
        return $this->inClinic($clinicId)->where('email', $email)->first();
    }

    /**
     * Make one of the clinic's people this vet, or nobody's [441]: anyone
     * else signing in as the vet stops, so a vet is one login. Not mass
     * assignable, like clinic_id — written here, scoped to the clinic.
     */
    public function setVet(int $clinicId, int $userId, ?string $vetId): void
    {
        DB::transaction(function () use ($clinicId, $userId, $vetId) {
            if ($vetId !== null) {
                $this->clearVet($clinicId, $vetId);
            }
            $this->inClinic($clinicId)->where('id', $userId)->update(['veterinarian_id' => $vetId]);
        });
    }

    /** Nobody in the clinic signs in as this vet any more. */
    public function clearVet(int $clinicId, string $vetId): int
    {
        return $this->inClinic($clinicId)->where('veterinarian_id', $vetId)->update(['veterinarian_id' => null]);
    }

    /**
     * The clinic's people: the account holder (a row that owns itself) and
     * the colleagues pointing at it — never another clinic's.
     *
     * @return Builder<User>
     */
    private function inClinic(int $clinicId): Builder
    {
        return User::where(fn ($q) => $q->where(fn ($o) => $o->where('id', $clinicId)->whereNull('clinic_id'))
            ->orWhere('clinic_id', $clinicId));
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

    /** The quick start put away, or brought back (App\Services\QuickStartService): the person's own row. */
    public function setQuickStartHidden(int $userId, bool $hidden): void
    {
        DB::table('users')->where('id', $userId)->update(['quick_start_hidden' => $hidden]);
    }

    /**
     * A new password out of a one-time link (App\Services\PasswordResetService),
     * hashed by the model's cast — and a new «remember me» token, so a browser
     * remembered by the old password does not sign itself back in.
     */
    public function resetPassword(User $user, string $password): void
    {
        $user->password = $password;
        $user->setRememberToken(Str::random(60));
        $user->save();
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

    /**
     * The plan the clinic has bought, with the space that goes with it: the
     * allowance (null for "whatever the plan comes with") and the blocks
     * charged for, which a plan change may move along with it
     * (App\Services\PlanService). Not mass assignable either, for the same
     * reason as the two above — what an account pays for is never taken from
     * anything a request could carry.
     */
    public function setPlan(User $user, string $plan, ?int $bytes, int $blocks): void
    {
        $user->plan = $plan;
        $user->storage_limit = $bytes;
        $user->paid_blocks = $blocks;
        // Buying a plan is a subscription: it takes back an end the clinic had
        // put on the one it was leaving, and is the only way back once that end
        // has passed (App\Services\SubscriptionService).
        $user->ends_at = null;
        $user->save();
    }

    /**
     * When the clinic's subscription ends, or NULL for one that is not ending
     * (App\Services\SubscriptionService). Set here with plan and space rather
     * than through update(), for the same reason: what an account is and what
     * it pays is never taken from anything a request could carry.
     */
    public function setEndsAt(User $user, ?string $at): void
    {
        $user->ends_at = $at;
        $user->save();
    }

    /**
     * The clinics whose subscription ended before $at: the accounts whose
     * records may be deleted once the grace period is over
     * (php artisan vetpal:purge-ended). Owners only — a colleague invited into
     * a clinic has no subscription of their own — and never an administrator's.
     *
     * One of the few queries that read across accounts, like the admin panel's
     * own: it is site-wide maintenance, not a clinic's work.
     *
     * @return array<int, User>
     */
    public function endedBefore(string $at, ?int $id = null): array
    {
        return User::whereNull('clinic_id')->where('is_admin', false)
            ->whereNotNull('ends_at')->where('ends_at', '<=', $at)
            ->when($id !== null, fn ($q) => $q->where('id', $id))
            ->orderBy('id')->get()->all();
    }

    /** End the user's sessions in other browsers (stored in the database), keeping $keep. Returns how many. */
    public function endOtherSessions(int $userId, string $keep): int
    {
        return DB::table('sessions')->where('user_id', $userId)->where('id', '!=', $keep)->delete();
    }

    /**
     * Write down the session this person has just signed in on [285] — the one
     * «one login per account» lets through
     * (App\Http\Middleware\EnsureSingleSession).
     *
     * A column written straight, without the model: it is bookkeeping about a
     * browser and not a change to the account, so it goes through no fillable
     * list, touches no timestamp, fires no event and is in no account log.
     */
    public function stampSession(int $userId, string $sessionId): void
    {
        DB::table('users')->where('id', $userId)->update(['session_id' => $sessionId]);
    }

    /** The user with this email, or with no email the first user (the one VetPal was set up with). */
    public function byEmailOrFirst(?string $email): ?User
    {
        return $email !== null ? User::where('email', $email)->first() : User::query()->orderBy('id')->first();
    }
}
