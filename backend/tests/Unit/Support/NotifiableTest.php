<?php

namespace Tests\Unit\Support;

use App\Support\Notifiable;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Who can be told about what: nothing about something that has passed, no
 * email without an email or without the owner having confirmed it, and no SMS
 * without a Greek or Cypriot mobile.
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

    /**
     * The same rule, written as the provider wants the number: digits, the
     * country code in front, no plus and no zeroes before it — so anything
     * bySms() allows can always be addressed, and nothing else has an
     * address at all.
     */
    public function test_a_mobile_is_written_with_its_country_code_for_the_provider(): void
    {
        $this->assertSame('306971234567', Notifiable::smsNumber('6971234567'));
        $this->assertSame('306971234567', Notifiable::smsNumber('+30 697 123 4567'));
        $this->assertSame('306971234567', Notifiable::smsNumber('0030-697.123.4567'));
        $this->assertSame('306971234567', Notifiable::smsNumber('306971234567'));
        $this->assertSame('35799123456', Notifiable::smsNumber('99123456'));
        $this->assertSame('35799123456', Notifiable::smsNumber('+357 99 123456'));

        foreach (['2109876543', '+44 7700 900123', '691234567', '', null] as $no) {
            $this->assertNull(Notifiable::smsNumber($no), var_export($no, true));
        }
    }

    public function test_an_email_needs_an_email(): void
    {
        $this->assertTrue(Notifiable::hasEmail('maria@example.com'));
        $this->assertTrue(Notifiable::hasEmail('  maria@example.com  '));
        foreach (['', null, 'maria', 'maria@', '@example.com', 'maria example.com'] as $no) {
            $this->assertFalse(Notifiable::hasEmail($no), var_export($no, true));
        }
    }

    /**
     * And the owner has to have said the address is theirs: what the row keeps
     * is the address they confirmed, so the one in it counts only while it is
     * still that address.
     */
    public function test_an_email_also_needs_the_owner_to_have_confirmed_it(): void
    {
        $this->assertTrue(Notifiable::byEmail('maria@example.com', 'maria@example.com'));
        // Written and read as addresses are, case and spaces aside.
        $this->assertTrue(Notifiable::byEmail('  Maria@Example.com ', 'maria@example.com'));

        // Nobody has confirmed anything yet.
        $this->assertFalse(Notifiable::byEmail('maria@example.com', null));
        $this->assertFalse(Notifiable::byEmail('maria@example.com', ''));
        // The clinic changed the address after it was confirmed: the new one is nobody's word but theirs.
        $this->assertFalse(Notifiable::byEmail('maria@work.example.com', 'maria@example.com'));
        // And an address that was confirmed but has since been taken out is no address at all.
        $this->assertFalse(Notifiable::byEmail(null, 'maria@example.com'));

        // An unconfirmed address is still an address: that is what draws the button
        // at all, which can() then greys out.
        $this->assertTrue(Notifiable::hasEmail('maria@example.com'));
    }

    /** The two rules together, as the lists and the sending both ask them. */
    public function test_a_channel_has_to_reach_the_owner_and_still_be_ahead(): void
    {
        Carbon::setTestNow('2026-10-29 14:30:00');
        $ahead = '2026-10-30 09:00:00';
        $gone = '2026-10-28 09:00:00';

        $this->assertTrue(Notifiable::can('sms', $ahead, null, null, '6900000001', true));
        $this->assertTrue(Notifiable::can('email', $ahead, 'maria@example.com', 'maria@example.com', null, true));
        // The owner is reachable, but it has already happened.
        $this->assertFalse(Notifiable::can('sms', $gone, 'maria@example.com', 'maria@example.com', '6900000001', true));
        $this->assertFalse(Notifiable::can('email', $gone, 'maria@example.com', 'maria@example.com', '6900000001', true));
        // It is ahead, but there is nothing to reach them on.
        $this->assertFalse(Notifiable::can('sms', $ahead, 'maria@example.com', 'maria@example.com', '2109876543', true));
        $this->assertFalse(Notifiable::can('email', $ahead, null, null, '6900000001', true));
        // It is ahead and they have an address, but it is not one they have confirmed.
        $this->assertFalse(Notifiable::can('email', $ahead, 'maria@example.com', null, '6900000001', true));
        // An SMS doesn't care either way: the address has nothing to do with it.
        $this->assertTrue(Notifiable::can('sms', $ahead, 'maria@example.com', null, '6900000001', true));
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
        $this->assertFalse(Notifiable::can('sms', $gone, null, null, '6900000001', true));
        $this->assertTrue(Notifiable::reaches('sms', null, '6900000001'));

        // Nor does the confirmation: an address waiting to be confirmed draws the
        // button (reaches), and can() is what disables it.
        $this->assertTrue(Notifiable::reaches('email', 'maria@example.com', null));
        $this->assertFalse(Notifiable::can('email', '2026-10-30', 'maria@example.com', null, null, true));
    }

    /**
     * The five answers a pair of buttons is drawn from, in one call: the
     * calendar, both dashboard lists and a record's own card all send exactly
     * these, so they are asked in one place rather than spelt out in four.
     */
    public function test_the_whole_state_of_a_pair_of_buttons_comes_in_one_answer(): void
    {
        Carbon::setTestNow('2026-10-29 14:30:00');
        $ahead = '2026-10-30 09:00:00';

        // A mobile and a confirmed address: everything on offer.
        $this->assertSame(
            ['can_sms' => true, 'can_email' => true, 'reach_sms' => true, 'reach_email' => true, 'email_unconfirmed' => false, 'opted_out' => false],
            Notifiable::state($ahead, 'maria@example.com', 'maria@example.com', '6900000001', true));

        // An address the owner has not confirmed: the button is drawn (reach) and
        // disabled (can), and says which of its two reasons it is.
        $this->assertSame(
            ['can_sms' => false, 'can_email' => false, 'reach_sms' => false, 'reach_email' => true, 'email_unconfirmed' => true, 'opted_out' => false],
            Notifiable::state($ahead, 'maria@example.com', null, '2109876543', true));

        // Gone by: nothing can be pressed, and both channels still reach the owner.
        $this->assertSame(
            ['can_sms' => false, 'can_email' => false, 'reach_sms' => true, 'reach_email' => true, 'email_unconfirmed' => false, 'opted_out' => false],
            Notifiable::state('2026-10-28 09:00:00', 'maria@example.com', 'maria@example.com', '6900000001', true));

        // Neither way to reach them: no buttons at all.
        $this->assertSame(
            ['can_sms' => false, 'can_email' => false, 'reach_sms' => false, 'reach_email' => false, 'email_unconfirmed' => false, 'opted_out' => false],
            Notifiable::state($ahead, null, null, '2109876543', true));
    }

    /**
     * An owner who has said no to these messages (owners.notify): neither
     * channel may be pressed, however well they could be reached, while both
     * buttons are still drawn and say why (`opted_out`).
     */
    public function test_an_owner_who_said_no_is_told_nothing_either_way(): void
    {
        Carbon::setTestNow('2026-10-29 14:30:00');
        $ahead = '2026-10-30 09:00:00';

        $this->assertFalse(Notifiable::can('sms', $ahead, 'maria@example.com', 'maria@example.com', '6900000001', false));
        $this->assertFalse(Notifiable::can('email', $ahead, 'maria@example.com', 'maria@example.com', '6900000001', false));
        $this->assertSame(
            ['can_sms' => false, 'can_email' => false, 'reach_sms' => true, 'reach_email' => true, 'email_unconfirmed' => false, 'opted_out' => true],
            Notifiable::state($ahead, 'maria@example.com', 'maria@example.com', '6900000001', false));

        // Only an explicit «no» says no: a row read without the column keeps what
        // every owner had before it.
        $this->assertFalse(Notifiable::wants('no'));
        $this->assertTrue(Notifiable::wants('yes'));
        $this->assertTrue(Notifiable::wants(null));
    }
}
