<?php

namespace Tests\Unit\Repositories;

use App\Repositories\SmsRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The two SMS counters on an account. What matters here is the shape of the
 * statements: each counts from the value in the row, in one statement, with
 * every value bound — never a number read into PHP, added to and written back,
 * which two messages going out at the same moment would both do from the same
 * count.
 */
class SmsRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_both_counters_move_in_the_row_itself_with_bound_values(): void
    {
        $q = $this->captureQueries(function () {
            (new SmsRepository)->spend(7, 1);
            (new SmsRepository)->credit(7, 500, 1000000);
        });

        // A message sent: counted forward from what the row holds, and only while
        // that many are left — the condition is inside the same statement, so two
        // sends can't both take the last one.
        $this->assertSame('UPDATE users SET sms_used = sms_used + ? WHERE id = ? AND sms_used + ? <= sms_credits', $q[0]['query']);
        $this->assertSame([1, 7, 1], $q[0]['bindings']);

        // More to send, the same way: never below what the account has already
        // sent, never past the guard, and both ends bound.
        $this->assertSame('UPDATE users SET sms_credits = LEAST(GREATEST(CAST(sms_credits AS SIGNED) + ?, CAST(sms_used AS SIGNED)), ?) WHERE id = ?',
            $q[1]['query']);
        $this->assertSame([500, 1000000, 7], $q[1]['bindings']);
    }

    /**
     * A message the provider refused is given back the same way it was taken:
     * one statement counting from the row, only while the account has sent
     * that many, and the test is `sms_used >= ?` rather than a subtraction,
     * the column being unsigned.
     */
    public function test_a_refused_message_is_given_back_in_the_row_itself(): void
    {
        $q = $this->captureQueries(fn () => (new SmsRepository)->giveBack(7, 1));

        $this->assertSame('UPDATE users SET sms_used = sms_used - ? WHERE id = ? AND sms_used >= ?', $q[0]['query']);
        $this->assertSame([1, 7, 1], $q[0]['bindings']);
    }

    public function test_the_counters_are_read_back_from_the_row(): void
    {
        $q = $this->captureQueries(fn () => (new SmsRepository)->counts(7));
        $this->assertSame('select `sms_credits`, `sms_used` from `users` where `id` = ? limit 1', $q[0]['query']);
        $this->assertSame([7], $q[0]['bindings']);
    }
}
