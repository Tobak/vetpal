<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The addresses a clinic has asked to join it, and the one-time links they
 * were asked with (App\Services\ClinicUserService).
 *
 * Like account_events and impersonations, this is a table *about* accounts
 * rather than one of a clinic's records, so it does not go through
 * App\Support\Tenant — but every query here is still scoped by the clinic it
 * is for, passed in rather than assumed, and the clinic is always an owner.
 *
 * byToken() is the one query that isn't, and has to be: whoever follows the
 * link out of their mail is signed in to nothing, and has no account here
 * yet to be signed in to. The token is the only thing that can find the row,
 * which is why it is unique in the database. It reads and never writes.
 */
class ClinicInvitationRepository
{
    /** The invitations this clinic is still waiting on. */
    public function pending(int $clinicId): array
    {
        return DB::table('clinic_invitations')
            ->where('user_id', $clinicId)->whereNull('accepted_at')
            ->orderBy('email')
            ->select('id', 'email', 'veterinarian_id', 'token_at', 'created_at')
            ->get()->all();
    }

    /** The invitation this clinic is waiting on for an address, if any: what a vet's card says [441]. */
    public function pendingFor(int $clinicId, string $email): ?object
    {
        return DB::table('clinic_invitations')
            ->where('user_id', $clinicId)->where('email', $email)->whereNull('accepted_at')
            ->select('id', 'email', 'veterinarian_id', 'token_at')
            ->first();
    }

    /** One of this clinic's invitations, to cancel or to ask again with. */
    public function find(int $clinicId, int $id): ?object
    {
        return DB::table('clinic_invitations')
            ->where('user_id', $clinicId)->where('id', $id)
            ->select('id', 'user_id', 'email', 'veterinarian_id', 'token_at', 'accepted_at')
            ->first();
    }

    /**
     * Whose invitation this is — read across every clinic, since whoever
     * follows it is signed in to nothing (see the class comment). The clinic
     * comes along with it: the page the link opens says who is asking, and
     * a closed clinic can't be joined.
     */
    public function byToken(string $hash): ?object
    {
        return DB::table('clinic_invitations as i')
            ->join('users as u', 'u.id', '=', 'i.user_id')
            ->where('i.token', $hash)
            ->select('i.id', 'i.user_id', 'i.email', 'i.veterinarian_id', 'i.token_at',
                'u.email as clinic_email', 'u.locale as clinic_locale', 'u.active as clinic_active')
            // The practice being joined, by the name it calls itself [330]:
            // whoever reads the invitation is being asked into the clinic and
            // not into somebody's account.
            ->selectRaw(User::nameSql('u').' as `clinic`')
            ->first();
    }

    /**
     * Remember the link just sent: the hash of its token and when. Asking the
     * same address again replaces the row's token, which is also what stops
     * the link sent before it — one live invitation per address per clinic,
     * as the unique index says.
     */
    public function remember(int $clinicId, string $email, string $hash, string $at, ?string $vetId = null): void
    {
        DB::table('clinic_invitations')->upsert(
            [['user_id' => $clinicId, 'email' => $email, 'veterinarian_id' => $vetId, 'token' => $hash, 'token_at' => $at,
                'accepted_at' => null, 'accepted_user_id' => null, 'created_at' => $at, 'updated_at' => $at]],
            ['user_id', 'email'],
            ['veterinarian_id', 'token', 'token_at', 'accepted_at', 'accepted_user_id', 'updated_at'],
        );
    }

    /**
     * Spend the link — one statement, so it works once and once only: a
     * second click changes no row and is told there is nothing left to
     * spend. Returns whether this call was the one that spent it.
     */
    public function spend(int $id, string $at): bool
    {
        return DB::table('clinic_invitations')->where('id', $id)->whereNotNull('token')
            ->update(['token' => null, 'token_at' => null, 'updated_at' => $at]) === 1;
    }

    /** Who the invitation turned into, so the clinic's list can say when they joined. */
    public function accepted(int $id, int $userId, string $at): void
    {
        DB::table('clinic_invitations')->where('id', $id)
            ->update(['accepted_at' => $at, 'accepted_user_id' => $userId, 'updated_at' => $at]);
    }

    /** Take back an invitation nobody has answered. */
    public function delete(int $clinicId, int $id): bool
    {
        return DB::table('clinic_invitations')->where('user_id', $clinicId)->where('id', $id)->delete() === 1;
    }

    /** Forget an address altogether — a colleague removed from the clinic leaves no invitation behind. */
    public function forget(int $clinicId, string $email): void
    {
        DB::table('clinic_invitations')->where('user_id', $clinicId)->where('email', $email)->delete();
    }
}
