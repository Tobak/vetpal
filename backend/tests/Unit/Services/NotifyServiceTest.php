<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Repositories\NotifyRepository;
use App\Services\NotificationService;
use App\Services\NotifyService;
use App\Services\SmsGateway;
use App\Services\SmsService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * The two windows a day's sending reaches over.
 *
 * They are what the dashboard's two lists are drawn over as well [305], so
 * this is one piece of arithmetic answering for the buttons and for the rows
 * under them — a day added to either const moves both, and neither can drift
 * from the other. What a day's sending actually *counts* and sends inside them
 * is Tests\Feature\Http\Controllers\Api\NotifyControllerTest, against real
 * records; the arithmetic is here, where it needs none.
 */
class NotifyServiceTest extends TestCase
{
    public function test_the_windows_are_the_day_and_the_next_and_the_day_and_its_week(): void
    {
        $this->assertSame(['date' => '2026-11-18', 'appointments' => '2026-11-19', 'notifications' => '2026-11-25'],
            NotifyService::windows('2026-11-18'));
        // Over a month's end, and over a leap day: the dates are counted and not
        // pasted together, so both windows cross either without arithmetic of ours.
        $this->assertSame(['date' => '2026-11-30', 'appointments' => '2026-12-01', 'notifications' => '2026-12-07'],
            NotifyService::windows('2026-11-30'));
        $this->assertSame(['date' => '2024-02-27', 'appointments' => '2024-02-28', 'notifications' => '2024-03-05'],
            NotifyService::windows('2024-02-27'));
    }

    /**
     * The reminders' end is the days the dashboard's Notifications list shows
     * and not a number of this service's [307]: one constant, so a button and
     * the list over which it stands cannot promise different weeks.
     */
    public function test_the_reminders_window_is_the_lists_own_week(): void
    {
        $this->assertSame(NotificationService::SHOW_DAYS_BEFORE, NotifyService::REMINDER_DAYS_AHEAD);
        $this->assertSame(CarbonImmutable::parse('2026-11-18')->addDays(NotificationService::SHOW_DAYS_BEFORE)->format('Y-m-d'),
            NotifyService::windows('2026-11-18')['notifications']);
    }

    /**
     * A day that is not a day is today — for the lists exactly as for the
     * buttons, which is the whole reason the reading of it lives in one place:
     * a dashboard asked for «2026-02-30» must not list one window while its
     * buttons promise another.
     */
    public function test_a_day_that_is_not_a_day_is_today(): void
    {
        $this->travelTo('2026-11-18 21:40:00');
        foreach (['', 'garbage', '2026-02-30', '2026-11-2', '18/11/2026', "2026-11-18' OR 1=1"] as $date) {
            $this->assertSame(['date' => '2026-11-18', 'appointments' => '2026-11-19', 'notifications' => '2026-11-25'],
                NotifyService::windows($date), $date);
        }
    }

    /**
     * The figure the other screens of a practice watch [333] is read off the
     * **clinic's** row and not the reader's, which is what makes it the same
     * news for everybody working there — an account holder is their own
     * clinic, so it costs them no query at all.
     *
     * No database: what is being checked is which row is asked, and the
     * counter moving with a real sending is
     * Tests\Feature\Http\Controllers\Api\NotifyControllerTest.
     */
    public function test_the_told_figure_is_the_clinics_own_row(): void
    {
        $service = new NotifyService(new NotifyRepository, app(SmsService::class), new SmsGateway);

        $owner = new User;
        $owner->told_count = 4;
        $this->assertSame(4, $service->told($owner));

        // A colleague reads the clinic's, never the 0 standing on their own row.
        $colleague = new User;
        $colleague->clinic_id = 1;
        $colleague->told_count = 0;
        $colleague->setRelation('clinicOwner', $owner);
        $this->assertSame(4, $service->told($colleague));
    }
}
