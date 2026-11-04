<?php

namespace App\Repositories;

use App\Models\PortalUser;
use Illuminate\Support\Facades\DB;

/**
 * The portal accounts themselves, and the one-time links that set a password
 * (App\Services\PortalAuthService).
 *
 * Like clinic_invitations and account_events this is a table *about* accounts
 * rather than one of a clinic's records, so it does not go through
 * App\Support\Tenant — there is no clinic in any of it.
 *
 * Only the sha256 of a link's token is kept: the token itself travels in the
 * message and is stored nowhere. It is unique because the link is the whole
 * of a public request — whoever follows it is signed in to nothing — and it
 * is NULL once spent, which is what makes a link work exactly once.
 */
class PortalLinkRepository
{
    /** The account for an address, or null. The address is the login, so it is unique. */
    public function byEmail(string $email): ?PortalUser
    {
        return PortalUser::where('email', $email)->first();
    }

    /** A new account for an address that has proved itself; the model hashes the password. */
    public function create(string $name, string $email, string $password, ?string $locale, string $passwordSetAt): PortalUser
    {
        $user = new PortalUser(['name' => $name, 'email' => $email, 'password' => $password,
            'locale' => $locale, 'password_set_at' => $passwordSetAt]);
        $user->save();

        return $user;
    }

    /** Save changed values (a password is hashed by the model's cast). Never the email: it is the login. */
    public function update(PortalUser $user, array $values): void
    {
        unset($values['email']);
        $user->fill($values)->save();
    }

    /**
     * Forget an account and the link that made it. Deleting the row is what
     * signs it out everywhere: the guard looks the account up by id on every
     * request, so an open tab is a 401 at its next move.
     */
    public function delete(PortalUser $user): void
    {
        DB::transaction(function () use ($user) {
            $this->forgetLinks((string) $user->email);
            $user->delete();
        });
    }

    /**
     * Accounts whose address no clinic lists any more, deleted in one
     * statement: what `php artisan vetpal:purge-ended` leaves behind, a whole
     * clinic having gone by cascade with no listener to hear it
     * (App\Listeners\ForgetPortalAccount). Returns how many went.
     */
    public function deleteOrphans(): int
    {
        // The addresses first: a NOT IN over a column that may be NULL needs the
        // nulls left out, or it answers nothing at all.
        $gone = PortalUser::whereNotIn('email', fn ($q) => $q->from('owners')->select('email')->whereNotNull('email'))
            ->pluck('email')->all();
        if ($gone === []) {
            return 0;
        }
        DB::table('portal_links')->whereIn('email', $gone)->delete();

        return PortalUser::whereIn('email', $gone)->delete();
    }

    /**
     * Remember the link just sent: the hash of its token and when. A fresh
     * link for the same address replaces the row, which is also what stops the
     * one sent before it — one live link per address, as the unique index says.
     */
    public function remember(string $email, string $hash, string $at): void
    {
        DB::table('portal_links')->upsert(
            [['email' => $email, 'token' => $hash, 'token_at' => $at, 'created_at' => $at, 'updated_at' => $at]],
            ['email'],
            ['token', 'token_at', 'updated_at'],
        );
    }

    /**
     * Whose link this is. Outside every scope there is, and it has to be:
     * whoever follows it is signed in to nothing and may not even have an
     * account yet, so the token is the only thing that can find the row.
     * It reads and never writes.
     */
    public function byToken(string $hash): ?object
    {
        return DB::table('portal_links')->where('token', $hash)
            ->select('id', 'email', 'token_at')->first();
    }

    /**
     * Spend the link — one statement, so it works once and once only: a
     * second click changes no row and is told there is nothing left to spend.
     * Returns whether this call was the one that spent it.
     */
    public function spend(int $id, string $at): bool
    {
        return DB::table('portal_links')->where('id', $id)->whereNotNull('token')
            ->update(['token' => null, 'token_at' => null, 'updated_at' => $at]) === 1;
    }

    /** Forget every link for an address (its account has gone, or it has just been used). */
    public function forgetLinks(string $email): void
    {
        DB::table('portal_links')->where('email', $email)->delete();
    }
}
