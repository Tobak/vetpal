<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The devices an owner has asked to be told on
 * (App\Services\PortalPushService).
 *
 * Like PortalLinkRepository this is a table *about* portal accounts and not
 * one of a clinic's records, so nothing here goes through App\Support\Tenant.
 *
 * One read does cross clinics, and it is the one the whole feature turns on:
 * `forOwner` is handed a (clinic, owner) pair — a record the clinic has just
 * saved — and answers with the devices of whoever reads that owner's records
 * in the portal. It is deliberately written as the exact mirror of what the
 * portal lets that person **read** (App\Repositories\PortalRepository):
 *
 *   both halves of the owner's key are bound and compared, never the code
 *     alone, because O001 is every clinic's first owner;
 *   the link to an account is the **address on the owner's row**, which is
 *     the only link there has ever been between the two and is worked out on
 *     every call rather than stored;
 *   a clinic that is switched off or whose subscription has run out matches
 *     nothing, exactly as EnsureClinicOpen and PortalOwner::clinics shut the
 *     portal itself.
 *
 * So a push can reach nobody the portal would not already show the same row
 * to. It writes nothing of any clinic's, and the only table it writes is its
 * own.
 */
class PushSubscriptionRepository
{
    /**
     * The devices to tell about a record of this clinic's belonging to this
     * owner. Empty for an owner with no portal account, an owner whose
     * address no longer matches one, and a clinic that is closed.
     *
     * The clinic's own name comes back with them: a push says who it is from,
     * and an owner is a client of however many practices. It is on the join
     * this read already makes, so it is not a second query.
     *
     * @return array<int, object> id, endpoint, p256dh, auth, locale, clinic
     */
    public function forOwner(int $clinicId, string $ownerId): array
    {
        return DB::table('portal_push_subscriptions as s')
            ->join('portal_users as pu', 'pu.id', '=', 's.portal_user_id')
            ->join('owners as o', 'o.email', '=', 'pu.email')
            ->join('users as u', 'u.id', '=', 'o.user_id')
            // Both halves of the owner's key, bound: the clinic and the code.
            ->where('o.user_id', $clinicId)
            ->where('o.owner_id', $ownerId)
            // A closed practice shows nothing in the portal and tells nobody anything.
            ->where('u.active', true)
            ->where(fn (Builder $q) => $q->whereNull('u.ends_at')->orWhere('u.ends_at', '>', now()))
            ->select('s.id', 's.endpoint', 's.p256dh', 's.auth', 'pu.locale')
            // What the practice calls itself, falling back to the account's
            // name [330]: on a lock screen it is all that says who this is
            // from, and the owner knows the clinic by its name.
            ->selectRaw(User::nameSql('u').' as `clinic`')
            ->get()->all();
    }

    /**
     * This device, listed again: the same browser subscribing twice replaces
     * its row rather than doubling it, which is what the unique hash of the
     * endpoint is for. It is also how the app re-registers a device silently
     * after a password change dropped it.
     */
    public function put(int $portalUserId, string $endpoint, string $p256dh, string $auth): void
    {
        DB::table('portal_push_subscriptions')->upsert([[
            'portal_user_id' => $portalUserId,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => $p256dh,
            'auth' => $auth,
            'created_at' => now(),
        ]], ['endpoint_hash'], ['portal_user_id', 'endpoint', 'p256dh', 'auth']);
    }

    /**
     * This device, off again. The account is in the where as well as the
     * endpoint: an endpoint is not a secret, and nobody signed in as one
     * reader may switch off another's device.
     */
    public function forget(int $portalUserId, string $endpoint): int
    {
        return DB::table('portal_push_subscriptions')
            ->where('portal_user_id', $portalUserId)
            ->where('endpoint_hash', hash('sha256', $endpoint))
            ->delete();
    }

    /**
     * Every device of one account — what a password set or reset does, beside
     * turning the other sessions away (App\Http\Middleware\EnsurePortalSession):
     * a password changed because somebody else had the device must not leave
     * that device being told things. One still in the owner's hands comes back
     * by itself the next time they open the portal (core/push.ts `sync`).
     */
    public function forgetAll(int $portalUserId): int
    {
        return DB::table('portal_push_subscriptions')->where('portal_user_id', $portalUserId)->delete();
    }

    /** Whether this account has any device listed at all — what the settings card draws. */
    public function countFor(int $portalUserId): int
    {
        return DB::table('portal_push_subscriptions')->where('portal_user_id', $portalUserId)->count();
    }

    /** A device the push service has given up on: it will never deliver again. */
    public function drop(int $id): void
    {
        DB::table('portal_push_subscriptions')->where('id', $id)->delete();
    }

    /** @param  list<int>  $ids */
    public function stampSent(array $ids): void
    {
        if ($ids !== []) {
            DB::table('portal_push_subscriptions')->whereIn('id', $ids)->update(['last_sent_at' => now()]);
        }
    }
}
