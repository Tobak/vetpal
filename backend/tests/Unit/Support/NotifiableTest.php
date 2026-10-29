<?php

namespace Tests\Unit\Support;

use App\Support\Notifiable;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Who can be told about what: nothing about something that has passed, no
 * email without an email, and no SMS without a Greek or Cypriot mobile.
 */
class NotifiableTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_nothing_is_sent_about_something_that_has_passed(): void
    {
        Carbon::setTestNow('2026-10-29 14:30:00');

        // An appointment goes by the minute: this morning is gone, this evening isn't.
        $this->assertTrue(Notifiable::hasPassed('2026-10-29 09:00:00'));
        $this->assertTrue(Notifiable::hasPassed('2026-10-28 23:59:59'));
        $this->assertFalse(Notifiable::hasPassed('2026-10-29 14:31:00'));
        $this->assertFalse(Notifiable::hasPassed('2026-10-30 08:00:00'));

        // A reminder goes by the day: today's is still for today.
        $this->assertFalse(Notifiable::hasPassed('2026-10-29'));
        $this->assertFalse(Notifiable::hasPassed('2026-11-10'));
        $this->assertTrue(Notifiable::hasPassed('2026-10-28'));

        // Nothing to be late for.
        $this->assertFalse(Notifiable::hasPassed(null));
        $this->assertFalse(Notifiable::hasPassed(''));
    }

    public function test_an_sms_needs_a_greek_or_cypriot_mobile(): void
    {
        // Greek mobiles: 69 and eight digits more, with or without the country code.
        foreach (['6900000001', '6971234567', '306900000001', '+30 697 123 4567', '0030 6912345678'] as $mobile) {
            $this->assertTrue(Notifiable::bySms($mobile), $mobile);
        }
        // Cypriot mobiles: 9 and seven digits more.
        foreach (['99123456', '96123456', '35799123456', '+357 97 123456'] as $mobile) {
            $this->assertTrue(Notifiable::bySms($mobile), $mobile);
        }
        // Landlines, foreign numbers, half a number and nothing at all: no SMS.
        foreach (['2109876543', '302109876543', '22123456', '35722123456', '+44 7700 900123',
            '691234567', '69123456789', '9912345', '991234567', 'όχι', '', null] as $no) {
            $this->assertFalse(Notifiable::bySms($no), var_export($no, true));
        }
    }

    public function test_an_email_needs_an_email(): void
    {
        $this->assertTrue(Notifiable::byEmail('maria@example.com'));
        $this->assertTrue(Notifiable::byEmail('  maria@example.com  '));
        foreach (['', null, 'maria', 'maria@', '@example.com', 'maria example.com'] as $no) {
            $this->assertFalse(Notifiable::byEmail($no), var_export($no, true));
        }
    }

    /** The two rules together, as the lists and the sending both ask them. */
    public function test_a_channel_has_to_reach_the_owner_and_still_be_ahead(): void
    {
        Carbon::setTestNow('2026-10-29 14:30:00');
        $ahead = '2026-10-30 09:00:00';
        $gone = '2026-10-28 09:00:00';

        $this->assertTrue(Notifiable::can('sms', $ahead, null, '6900000001'));
        $this->assertTrue(Notifiable::can('email', $ahead, 'maria@example.com', null));
        // The owner is reachable, but it has already happened.
        $this->assertFalse(Notifiable::can('sms', $gone, 'maria@example.com', '6900000001'));
        $this->assertFalse(Notifiable::can('email', $gone, 'maria@example.com', '6900000001'));
        // It is ahead, but there is nothing to reach them on.
        $this->assertFalse(Notifiable::can('sms', $ahead, 'maria@example.com', '2109876543'));
        $this->assertFalse(Notifiable::can('email', $ahead, null, '6900000001'));
    }

    /**
     * The owner's half on its own: what the lists send as reach_sms / reach_email,
     * because a channel that can never reach them draws no icon, while one kept
     * from sending only by the clock draws a disabled one.
     */
    public function test_reaching_the_owner_is_asked_without_the_clock(): void
    {
        Carbon::setTestNow('2026-10-29 14:30:00');
        $gone = '2026-10-28 09:00:00';

        $this->assertTrue(Notifiable::reaches('sms', null, '6900000001'));
        $this->assertTrue(Notifiable::reaches('email', 'maria@example.com', null));
        $this->assertFalse(Notifiable::reaches('sms', 'maria@example.com', '2109876543'));
        $this->assertFalse(Notifiable::reaches('email', null, '6900000001'));

        // The time it is about doesn't come into it: can() says no about something
        // gone, reaches() still says the owner could be told about something else.
        $this->assertFalse(Notifiable::can('sms', $gone, null, '6900000001'));
        $this->assertTrue(Notifiable::reaches('sms', null, '6900000001'));
    }
}
