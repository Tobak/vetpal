<?php

namespace Tests\Feature\Services;

use App\Services\CalendarService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class CalendarServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_week_includes_monday_morning_to_sunday_night_only(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        foreach (['2026-10-18 23:59:59', '2026-10-19 00:00:00', '2026-10-25 23:59:59', '2026-10-26 00:00:00'] as $t) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $t, 'status' => 'scheduled']);
        }

        $week = app(CalendarService::class)->week('2026-10-22', null);
        $this->assertSame('2026-10-19', $week['monday']);
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-25 23:59:59'], array_column($week['appointments'], 'start_time'));
        $this->assertSame('Λούνα', $week['appointments'][0]['patient']);
    }

    /**
     * Whether the owner can be told, read off the real query rather than a
     * model built by hand: an owner who has confirmed their address can be
     * emailed, and one who has not is shown the button disabled, with the
     * reason beside it. Both come out of columns the eager load has to fetch —
     * leaving one out made every owner look unconfirmed and no email could be
     * sent to anybody.
     */
    public function test_the_notify_buttons_read_the_owner_as_the_rules_need_them(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient(); // Μαρία: a mobile, and an address she has confirmed
        $this->create('appointments', ['patient_id' => $patient->patient_id,
            'start_time' => now()->addDay()->format('Y-m-d H:i:00'), 'status' => 'scheduled']);
        $monday = now()->addDay()->format('Y-m-d');

        $card = app(CalendarService::class)->week($monday, null)['appointments'][0];
        $this->assertSame([true, true, true, true],
            [$card['can_email'], $card['reach_email'], $card['can_sms'], $card['reach_sms']]);
        $this->assertFalse($card['email_unconfirmed']);

        // The same address, unconfirmed: the button is still drawn and says why it can't be used.
        Tenant::table('owners')->update(['email_confirmed_as' => null, 'email_confirmed_at' => null]);
        $card = app(CalendarService::class)->week($monday, null)['appointments'][0];
        $this->assertSame([false, true, true], [$card['can_email'], $card['reach_email'], $card['email_unconfirmed']]);
    }
}
