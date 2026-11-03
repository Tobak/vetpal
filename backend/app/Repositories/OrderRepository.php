<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * What a clinic has picked to buy — a package of SMS, space on top of its
 * plan, or a plan — and the payments made for them (App\Services\OrderService).
 *
 * Like account_events, impersonations and clinic_invitations, this is a table
 * *about* accounts rather than one of a clinic's records, so it does not go
 * through App\Support\Tenant. Every query here is scoped by the clinic it is
 * for, passed in rather than assumed — including the one that looks a token
 * up, which is what makes this unlike ClinicInvitationRepository::byToken:
 * whoever follows an invitation has no account here yet, while whoever pays
 * is signed in as the account holder. The token narrows the search; it is
 * never what grants the right.
 */
class OrderRepository
{
    /**
     * Remember what the clinic is about to pay for. Returns the order's id.
     *
     * $what holds the columns of that kind and nothing else — `sms` for a
     * package, `gb` and `blocks` for space, and `plan` with those two for a
     * plan (a downgrade may have to take space on in the same purchase) — so a
     * row can never half-describe two things at once.
     *
     * @param  array{sms?: int, plan?: string, gb?: float, blocks?: int}  $what
     */
    public function add(int $clinicId, string $kind, array $what, int $priceCents, string $hash, string $expiresAt): int
    {
        return (int) DB::table('orders')->insertGetId([
            'user_id' => $clinicId,
            'kind' => $kind,
            'plan' => $what['plan'] ?? null,
            'sms' => $what['sms'] ?? null,
            'gb' => $what['gb'] ?? null,
            'blocks' => $what['blocks'] ?? null,
            'price_cents' => $priceCents,
            'token' => $hash,
            'expires_at' => $expiresAt,
            'paid_at' => null,
            'created_at' => now(),
        ]);
    }

    /**
     * The order that address is for — this clinic's and no other, so a token
     * belonging to someone else is simply not there. Paid or not comes back
     * with it: a clinic pressing Back onto a payment it has already made is
     * told so, rather than told the payment never existed.
     */
    public function byToken(int $clinicId, string $hash): ?object
    {
        return DB::table('orders')
            ->where('user_id', $clinicId)->where('token', $hash)
            ->select('id', 'user_id', 'kind', 'plan', 'sms', 'gb', 'blocks', 'price_cents', 'expires_at', 'paid_at')
            ->first();
    }

    /**
     * Make the payment — one statement, so it happens once and once only: a
     * second request changes no row, is told so, and buys nothing. This is
     * the whole safety of the feature, and it is the same shape as
     * SmsRepository::spend: the row's own state decides, inside the one
     * statement, so two requests arriving together can't both succeed.
     *
     * Returns whether this call was the one that made it.
     */
    public function claim(int $id, string $at): bool
    {
        return DB::table('orders')->where('id', $id)->whereNull('paid_at')
            ->update(['paid_at' => $at]) === 1;
    }

    /** Drop an order the clinic walked away from. Only its own, and only one not yet paid. */
    public function delete(int $clinicId, int $id): bool
    {
        return DB::table('orders')
            ->where('user_id', $clinicId)->where('id', $id)->whereNull('paid_at')
            ->delete() === 1;
    }

    /**
     * Clear this clinic's orders that were never paid and can no longer be:
     * an order freezes a price, so one left behind is of no use to anybody.
     * A paid one is never touched — it is what the account's log is matched
     * against.
     */
    public function clearStale(int $clinicId, string $before): void
    {
        DB::table('orders')
            ->where('user_id', $clinicId)->whereNull('paid_at')->where('expires_at', '<', $before)
            ->delete();
    }
}
