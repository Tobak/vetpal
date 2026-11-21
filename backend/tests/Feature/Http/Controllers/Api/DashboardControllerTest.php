<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_counts_and_upcoming_appointments_from_today(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled', 'reason' => 'Έλεγχος']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => now()->subDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled']); // past
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => now()->addDays(2)->format('Y-m-d 10:00:00'), 'status' => 'cancelled']);

        $this->api()->getJson('/api/dashboard')->assertOk()
            ->assertJsonPath('date', now()->format('Y-m-d'))
            ->assertJsonPath('counts.patients', 1)->assertJsonPath('counts.owners', 1)->assertJsonMissingPath('counts.species')
            ->assertJsonPath('missed.count', 0)
            ->assertJsonCount(1, 'upcoming')
            ->assertJsonPath('upcoming.0.patient', 'Λούνα')->assertJsonPath('upcoming.0.reason', 'Έλεγχος');
    }

    public function test_todays_appointments_show_from_the_current_hour_on(): void
    {
        $this->travelTo('2026-10-26 14:35:00');
        $patient = $this->makePatient();
        foreach (['2026-10-26 09:00:00', '2026-10-26 14:15:00', '2026-10-26 16:00:00'] as $t) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $t, 'status' => 'scheduled']);
        }

        // 09:00 is over; 14:15 is in the hour running now, so it still shows.
        $this->api()->getJson('/api/dashboard')->assertOk()
            ->assertJsonPath('date', '2026-10-26')
            ->assertJsonCount(2, 'upcoming')
            ->assertJsonPath('upcoming.0.start_time', '2026-10-26 14:15')
            ->assertJsonPath('upcoming.1.start_time', '2026-10-26 16:00');
    }

    public function test_upcoming_from_a_chosen_date(): void
    {
        // Away from the dates below: the day asked for must not be today, whose
        // list starts at the hour running now and would drop its midnight one.
        $this->travelTo('2026-10-20 08:00:00');
        $patient = $this->makePatient();
        foreach (['2026-11-01 09:00:00', '2026-11-02 00:00:00', '2026-11-05 10:00:00'] as $t) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $t, 'status' => 'scheduled']);
        }

        // That day and the next, which is what the two buttons send over [305]:
        // the 1st is behind it and the 5th past its end, and the answer says
        // where the end is.
        $this->api()->getJson('/api/dashboard?date=2026-11-02')->assertOk()
            ->assertJsonPath('date', '2026-11-02')
            ->assertJsonPath('notify.appointments_until', '2026-11-03')
            ->assertJsonCount(1, 'upcoming')
            ->assertJsonPath('upcoming.0.start_time', '2026-11-02 00:00');
        // The 5th is read from the 4th, the first day whose window holds it.
        $this->api()->getJson('/api/dashboard?date=2026-11-04')->assertOk()
            ->assertJsonCount(1, 'upcoming')
            ->assertJsonPath('upcoming.0.start_time', '2026-11-05 10:00');
        // Counts don't depend on the date.
        $this->api()->getJson('/api/dashboard?date=2030-01-01')->assertJsonPath('counts.patients', 1)->assertJsonCount(0, 'upcoming');
    }

    /** The reminders of the list's own week [306], which the payload says the length of. */
    public function test_notifications_due_within_a_week_of_the_date(): void
    {
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Νίκος Ιωάννου', 'status' => 'active']);
        $this->api()->postJson('/api/records/reminders', ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-11-10',
            'every_years' => '1', 'veterinarian_id' => $vet->veterinarian_id])->assertCreated();

        $this->api()->getJson('/api/dashboard?date=2026-11-02')->assertJsonCount(0, 'notifications');
        $this->api()->getJson('/api/dashboard?date=2026-11-03')->assertJsonCount(1, 'notifications')
            // The week the list reads, and the day the sending reaches: the same day
            // [307], so the row drawn here is a row the button writes about.
            ->assertJsonPath('notification_days', 7)->assertJsonPath('notify.until', '2026-11-10')
            ->assertJsonPath('notifications.0.due_date', '2026-11-10')->assertJsonPath('notifications.0.days_left', 7)
            ->assertJsonPath('notifications.0.title', 'Εμβόλιο')->assertJsonPath('notifications.0.patient', 'Λούνα')
            ->assertJsonPath('notifications.0.owner_phone', '306900000001')
            // The vet the reminder is for, shown with every one of its occurrences.
            ->assertJsonPath('notifications.0.vet', 'Δρ. Νίκος Ιωάννου')
            ->assertJsonPath('notifications.0.number', 1)->assertJsonPath('notifications.0.total', 51);
        $this->api()->getJson('/api/dashboard?date=2026-11-11')->assertJsonCount(0, 'notifications'); // expired
        $this->api()->getJson('/api/dashboard?date=2027-11-10')->assertJsonPath('notifications.0.days_left', 0) // next year's
            ->assertJsonPath('notifications.0.number', 2);
    }

    public function test_invalid_dates_fall_back_to_today(): void
    {
        foreach (['garbage', '2026-02-30', "2026-11-02' OR 1=1"] as $date) {
            $this->api()->getJson('/api/dashboard?date='.urlencode($date))->assertOk()->assertJsonPath('date', now()->format('Y-m-d'));
        }
        $this->api()->getJson('/api/dashboard?date[]=x')->assertOk()->assertJsonPath('date', now()->format('Y-m-d'));
    }
}
