<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one-time links that let a clinic's person choose a new password
 * (App\Services\PasswordResetService), in Laravel's own
 * password_reset_tokens: one row per address, so asking again replaces the
 * link sent before.
 *
 * Like portal_links this is a table *about* accounts rather than one of a
 * clinic's records, so it does not go through App\Support\Tenant. Only the
 * sha256 of a token is kept — the token travels in the message alone — and
 * spending a link deletes its row in one statement, which is what makes it
 * work exactly once.
 */
class PasswordResetRepository
{
    /** The account that signs in with this address, or null. */
    public function accountFor(string $email): ?User
    {
        return User::where('email', $email)->first();
    }

    /** Remember the link just sent; a fresh one for the same address replaces it. */
    public function remember(string $email, string $hash, string $at): void
    {
        DB::table('password_reset_tokens')->upsert(
            [['email' => $email, 'token' => $hash, 'created_at' => $at]],
            ['email'],
            ['token', 'created_at'],
        );
    }

    /**
     * Whose link this is. Outside every scope, and it has to be: whoever
     * follows it is signed in to nothing, so the token is all there is.
     */
    public function byToken(string $hash): ?object
    {
        return DB::table('password_reset_tokens')->where('token', $hash)
            ->select('email', 'created_at')->first();
    }

    /**
     * Spend the link — one statement on the row still holding this hash, so of
     * two clicks arriving together exactly one gets through. Returns whether
     * this call was the one that spent it.
     */
    public function spend(string $hash): bool
    {
        return DB::table('password_reset_tokens')->where('token', $hash)->delete() === 1;
    }
}
