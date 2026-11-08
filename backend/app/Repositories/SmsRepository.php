<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * The two SMS counters on an account: how many it has been given
 * (sms_credits) and how many it has sent (sms_used).
 *
 * Both are moved by one statement that counts from the value in the row —
 * `SET sms_used = sms_used + ?` — and never by reading a number, adding to it
 * in PHP and writing it back: two messages going out at the same moment would
 * then read the same count and one of them would be lost. That is also why
 * nothing here takes a User: the row is the truth, not an object we are
 * holding. The counters are read back afterwards to say what they came to.
 *
 * Neither is ever written outside this class (they are not mass assignable,
 * App\Models\User::$fillable). sms_used counts forward for everything that
 * happens: the one thing that takes it back is giveBack(), for a message the
 * provider refused after it had been counted — which is not a message the
 * account has sent.
 */
class SmsRepository
{
    /**
     * Give the account $sms more to send — a package it ordered, or some we
     * gave it. A negative $sms takes some back, never below what the account
     * has already sent, and the total never goes past $max.
     */
    public function credit(int $userId, int $sms, int $max): void
    {
        // Both columns are unsigned, so the arithmetic is done signed: MySQL
        // refuses an unsigned column that would come out below zero.
        DB::update('UPDATE users SET sms_credits = LEAST(GREATEST(CAST(sms_credits AS SIGNED) + ?, CAST(sms_used AS SIGNED)), ?) WHERE id = ?',
            [$sms, $max, $userId]);
    }

    /**
     * Count $count messages as sent, but only while that many are left: the
     * row's own numbers decide, inside the one statement, so two sends at the
     * same moment can never both take the last message. Returns whether they
     * were counted — false means there weren't that many left and nothing
     * changed.
     */
    public function spend(int $userId, int $count): bool
    {
        // sms_used + ? <= sms_credits, not sms_credits - sms_used >= ?: the
        // columns are unsigned, and a subtraction that came out below zero
        // would be an error rather than a "no".
        return DB::update('UPDATE users SET sms_used = sms_used + ? WHERE id = ? AND sms_used + ? <= sms_credits',
            [$count, $userId, $count]) === 1;
    }

    /**
     * Take $count back off what the account has sent, but only while it has
     * sent that many: the one place a counter here ever goes backwards, and
     * it is there for the one thing that can happen between taking the
     * message and sending it — the provider refusing it
     * (App\Services\SmsGateway). A message that never left is not a message
     * the clinic has sent, and it must not be one it has paid for.
     *
     * It keeps the rule that matters all the same: one statement, counting
     * from the value in the row, so two of them at the same moment cannot
     * read the same number. Returns whether it was taken back.
     */
    public function giveBack(int $userId, int $count): bool
    {
        // sms_used >= ?, not sms_used - ? >= 0: the column is unsigned, and a
        // subtraction that came out below zero would be an error rather than a "no".
        return DB::update('UPDATE users SET sms_used = sms_used - ? WHERE id = ? AND sms_used >= ?',
            [$count, $userId, $count]) === 1;
    }

    /** What the account has been given and what it has sent, as the row has it now. */
    public function counts(int $userId): object
    {
        return DB::table('users')->select('sms_credits', 'sms_used')->where('id', $userId)->first()
            ?? (object) ['sms_credits' => 0, 'sms_used' => 0];
    }
}
