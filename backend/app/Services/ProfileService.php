<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\UserRepository;
use Illuminate\Http\Request;

/**
 * A signed-in user's own settings: name and email, password, language.
 * (Checking the current password and that a new email is free is done by
 * the request's validation, App\Http\Controllers\Api\ProfileController.)
 */
class ProfileService
{
    public function __construct(private UserRepository $users, private AuthService $auth) {}

    public function updateDetails(User $user, string $name, string $email): array
    {
        $this->users->update($user, ['name' => $name, 'email' => $email]);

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
}
