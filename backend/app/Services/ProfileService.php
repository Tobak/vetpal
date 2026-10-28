<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\UserRepository;
use Illuminate\Http\Request;

/**
 * A signed-in user's own settings: name, password, language, and how much
 * room its files may take. Not its email: that is what the account signs in
 * with, set when it is created and changed by us in the database, never
 * through the app (App\Repositories\UserRepository::update drops it).
 * (Checking the current password is done by the request's validation,
 * App\Http\Controllers\Api\ProfileController.)
 */
class ProfileService
{
    public function __construct(private UserRepository $users, private AuthService $auth, private StorageService $storage,
        private AccountEventRepository $events) {}

    public function updateDetails(User $user, string $name): array
    {
        $this->users->update($user, ['name' => $name]);

        return $this->auth->publicUser($user);
    }

    /**
     * A new password: this session goes on (with a new ID), every other one —
     * other browsers, other devices, someone who knew the old password — ends.
     */
    public function changePassword(Request $request, User $user, string $password): void
    {
        $this->users->update($user, ['password' => $password]);
        $request->session()->regenerate();
        $this->users->endOtherSessions($user->id, $request->session()->getId());
    }

    public function setLocale(User $user, string $locale): array
    {
        $this->users->update($user, ['locale' => $locale]);

        return $this->auth->publicUser($user);
    }

    /** How full the clinic is and the room it can add itself. */
    public function storage(User $user): array
    {
        return $this->storage->settings($user);
    }

    /**
     * The space the clinic asks for, in GB — at least what its plan comes
     * with. This is the one place that changes what it is charged for: the
     * blocks above its plan are recorded with the allowance. Nothing is
     * actually charged yet.
     *
     * @throws RecordException 422 if it is outside what the clinic may set
     */
    public function setStorage(User $user, mixed $gb): array
    {
        $plan = (string) $user->plan;
        $blocks = max(0, (int) $user->paid_blocks);
        $bytes = $this->storage->selfServeBytes($gb, $plan, $blocks);
        // Never below the room it already has: an administrator may have given it
        // more than it bought, and buying more must not take that away. Nor below
        // what it is already charged for — selfServeBytes refuses that, and this
        // says it again where the rate is written, since a rate is money.
        $this->users->setBoughtSpace($user, max($bytes, $this->storage->limit($user)),
            max($blocks, StorageService::blocksFor($plan, (float) $gb)));
        // The clinic's own purchase, for the log an administrator reads.
        $now = max(0, (int) $user->refresh()->paid_blocks);
        if ($now !== $blocks) {
            $this->events->add($user->id, $user, 'space', (string) $blocks, (string) $now, StorageService::monthlyRate($plan, $now));
        }

        return $this->storage->settings($user->refresh());
    }
}
