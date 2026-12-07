<?php

namespace App\Repositories;

use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The confirmation state of an owner's email address: the address they
 * confirmed (email_confirmed_as, email_confirmed_at) and the one-time link
 * waiting to be followed (email_token — its hash only — with the address it
 * went to and when).
 *
 * byToken() is one of the very few queries in VetPal outside the tenant, and
 * it has to be: the owner following the link out of their mail is signed in
 * to nothing, and codes repeat between clinics (O001 is every clinic's first
 * owner), so the token is the only thing that can find the row — which is why
 * it is unique in the database. It reads and never writes; the write that
 * follows goes through the tenant like every other, for the clinic the token
 * itself named.
 */
class OwnerEmailRepository
{
    /** One owner of the clinic in hand, with everything the confirmation rules need. */
    public function find(string $ownerId): ?object
    {
        return Tenant::table('owners')
            ->where('owner_id', $ownerId)
            ->select('owner_id', 'name', 'email', 'email_confirmed_as', 'email_confirmed_at',
                'email_token', 'email_token_for', 'email_token_at', 'notify', 'portal_invite')
            ->first();
    }

    /**
     * Whose link this is — read across every clinic, since whoever follows it
     * is signed in to nothing (see the class comment). The clinic comes along
     * with it: the message was from them, the page the link opens says who is
     * asking, and a new link would go out in their language.
     */
    public function byToken(string $hash): ?object
    {
        return DB::table('owners as o')
            ->join('users as u', 'u.id', '=', 'o.user_id')
            ->where('o.email_token', $hash)
            ->select('o.user_id', 'o.owner_id', 'o.name', 'o.email', 'o.email_token_for', 'o.email_token_at', 'o.portal_invite',
                'u.email as clinic_email', 'u.locale as clinic_locale')
            // What the practice calls itself, falling back to the account's
            // name [330]: the clinic as the owner reading the message knows it.
            ->selectRaw(User::nameSql('u').' as `clinic`')
            ->first();
    }

    /**
     * The clinic a message goes out for: whose name it carries, whose address
     * a reply reaches, and whose language it is written in. By the user, that
     * being what it is.
     */
    public function clinic(int $userId): ?object
    {
        // `name` is the **clinic's** name [330] — what it calls itself, or the
        // account's own where it has not said — because that is what a message
        // to one of its clients is from. Resolved here, so every service that
        // asks this for a letter, an SMS or a push reads the one name.
        return DB::table('users')->where('id', $userId)
            ->select('email', 'locale')
            ->selectRaw(User::nameSql().' as `name`')
            ->first();
    }

    /** Remember the link just sent: the hash of its token, the address it went to, and when. */
    public function setToken(string $ownerId, string $hash, string $for, string $at): void
    {
        Tenant::table('owners')->where('owner_id', $ownerId)
            ->update(['email_token' => $hash, 'email_token_for' => $for, 'email_token_at' => $at]);
    }

    /**
     * The address is confirmed, and the link spent — one statement, so a
     * second click finds nothing left to spend. The address is matched again
     * here, because a link confirms the address it was sent to and no other:
     * should the clinic have changed the email meanwhile, this changes no row
     * at all. Returns whether it did.
     */
    public function confirm(string $ownerId, string $for, string $at): bool
    {
        return Tenant::table('owners')->where('owner_id', $ownerId)->where('email', $for)
            ->update(['email_confirmed_as' => $for, 'email_confirmed_at' => $at,
                'email_token' => null, 'email_token_for' => null, 'email_token_at' => null]) === 1;
    }
}
