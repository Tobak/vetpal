<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class CalendarControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_returns_the_week_of_any_date(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-12-30 09:30:00', 'status' => 'scheduled']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2027-01-04 09:30:00', 'status' => 'scheduled']);

        $this->api()->getJson('/api/calendar?week=2027-01-01')->assertOk()
            ->assertJsonPath('monday', '2026-12-28')->assertJsonPath('date', '2027-01-01')
            ->assertJsonCount(1, 'appointments')
            ->assertJsonPath('appointments.0.patient', 'Λούνα')
            ->assertJsonPath('appointments.0.start_time', '2026-12-30 09:30:00');
    }

    public function test_filters_by_vet(): void
    {
        $patient = $this->makePatient();
        $a = $this->create('veterinarians', ['name' => 'A', 'status' => 'active']);
        $b = $this->create('veterinarians', ['name' => 'B', 'status' => 'active']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'scheduled', 'veterinarian_id' => $a->veterinarian_id]);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-21 09:00:00', 'status' => 'scheduled', 'veterinarian_id' => $b->veterinarian_id]);

        $this->api()->getJson('/api/calendar?week=2026-10-21')->assertJsonCount(2, 'appointments');
        $this->api()->getJson('/api/calendar?week=2026-10-21&vet='.$b->veterinarian_id)->assertJsonCount(1, 'appointments')->assertJsonPath('appointments.0.vet', 'B');
    }

    /** One room's week, exactly as one vet's: the card names its room either way. */
    public function test_filters_by_room(): void
    {
        $patient = $this->makePatient();
        $surgery = $this->create('rooms', ['name' => 'Χειρουργείο']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00',
            'status' => 'scheduled', 'room_id' => $this->roomId()]);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-21 09:00:00',
            'status' => 'scheduled', 'room_id' => $surgery->room_id]);

        $this->api()->getJson('/api/calendar?week=2026-10-21')->assertJsonCount(2, 'appointments')
            ->assertJsonPath('appointments.0.room', 'Room 1');
        $this->api()->getJson('/api/calendar?week=2026-10-21&room='.$surgery->room_id)
            ->assertJsonCount(1, 'appointments')->assertJsonPath('appointments.0.room', 'Χειρουργείο');
    }

    /** Dragged onto an hour its room is already taken at: moved, and said. */
    public function test_a_drag_into_a_taken_room_is_saved_and_said(): void
    {
        $patient = $this->makePatient();
        $day = now()->addDays(2)->format('Y-m-d');
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$day 14:00:00",
            'end_time' => "$day 14:30:00", 'status' => 'scheduled', 'room_id' => $this->roomId()]);
        $a = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$day 10:00:00",
            'end_time' => "$day 10:30:00", 'status' => 'scheduled', 'room_id' => $this->roomId()]);

        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 14:15"])->assertOk()
            ->assertJsonPath('data.start_time', "$day 14:15:00")
            ->assertJsonPath('warnings.0', 'Room «Room 1» is taken 14:00–14:30 (Λούνα).');

        // Out of the way again: nothing to say.
        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 16:00"])->assertOk()
            ->assertJsonPath('warnings', []);
    }

    public function test_invalid_dates_show_the_current_week(): void
    {
        foreach (['garbage', '2026-02-30', ''] as $week) {
            $this->api()->getJson('/api/calendar?week='.$week)->assertOk()->assertJsonPath('monday', now()->startOfWeek()->format('Y-m-d'));
        }
        $this->api()->getJson('/api/calendar?week[]=x')->assertOk();
    }

    public function test_dragging_moves_a_scheduled_appointment_keeping_its_length(): void
    {
        $patient = $this->makePatient();
        $day = now()->addDays(2)->format('Y-m-d');
        $a = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$day 10:00:00", 'end_time' => "$day 10:30:00", 'status' => 'scheduled']);

        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 14:15"])->assertOk()
            ->assertJsonPath('data.start_time', "$day 14:15:00")->assertJsonPath('data.end_time', "$day 14:45:00")
            ->assertJsonPath('message', "Appointment moved to $day 14:15.");
        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 14:20"])->assertStatus(422);
        $this->api()->patchJson('/api/calendar/appointments/A999', ['start_time' => "$day 14:15"])->assertNotFound();

        $done = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$day 09:00:00", 'status' => 'cancelled']);
        $this->api()->patchJson("/api/calendar/appointments/$done->appointment_id", ['start_time' => "$day 11:00"])->assertStatus(409);
        $this->assertDatabaseHas('appointments', ['appointment_id' => $done->appointment_id, 'start_time' => "$day 09:00:00"]);
    }

    /**
     * The answer says what may be sent about it where it has landed: an
     * appointment dragged out of the past can be told about again, and the
     * calendar's buttons come alive on the card without the week being read
     * over again. The stamps are the moved row's own too — a retime drops them
     * (App\Listeners\ForgetNotified), so the tick goes with the time it was
     * about.
     */
    public function test_a_move_says_what_may_be_sent_about_it_now(): void
    {
        $patient = $this->makePatient();
        $gone = now()->subDays(2)->format('Y-m-d');
        $a = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$gone 10:00:00",
            'end_time' => "$gone 10:30:00", 'status' => 'scheduled', 'sms_sent_at' => "$gone 09:00:00"]);

        // Where it is, nothing can be sent about it: the hour has gone.
        $this->api()->getJson("/api/calendar?week=$gone")->assertOk()
            ->assertJsonPath('appointments.0.can_sms', false)->assertJsonPath('appointments.0.can_email', false);

        $day = now()->addDays(2)->format('Y-m-d');
        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 11:00"])->assertOk()
            ->assertJsonPath('notify.can_sms', true)->assertJsonPath('notify.can_email', true)
            ->assertJsonPath('notify.reach_sms', true)->assertJsonPath('notify.reach_email', true)
            ->assertJsonPath('notify.email_unconfirmed', false)
            ->assertJsonPath('notify.due_at', "$day 11:00")
            // Told of the hour it has left behind, which is no longer true of it.
            ->assertJsonPath('notify.sms_sent_at', null)->assertJsonPath('notify.email_sent_at', null);
    }

    /** An owner neither channel reaches: moved all the same, and still nothing to send. */
    public function test_a_move_says_so_where_the_owner_cannot_be_reached(): void
    {
        $patient = $this->makePatient();
        Tenant::table('owners')->update(['phone' => '2109876543', 'email' => null, 'email_confirmed_as' => null]);
        $day = now()->addDays(2)->format('Y-m-d');
        $a = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$day 10:00:00", 'status' => 'scheduled']);

        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 11:00"])->assertOk()
            ->assertJsonPath('notify.can_sms', false)->assertJsonPath('notify.can_email', false)
            ->assertJsonPath('notify.reach_sms', false)->assertJsonPath('notify.reach_email', false);
    }

    public function test_resizing_sets_a_new_end(): void
    {
        $patient = $this->makePatient();
        $day = now()->addDays(2)->format('Y-m-d');
        $a = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => "$day 10:00:00", 'end_time' => "$day 10:30:00", 'status' => 'scheduled']);

        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 10:00", 'end_time' => "$day 11:15"])->assertOk()
            ->assertJsonPath('data.start_time', "$day 10:00:00")->assertJsonPath('data.end_time', "$day 11:15:00");
        $this->api()->patchJson("/api/calendar/appointments/$a->appointment_id", ['start_time' => "$day 10:00", 'end_time' => "$day 10:00"])->assertStatus(422)
            ->assertJsonFragment(['«End Time» must be after «start time»']);
        $this->assertDatabaseHas('appointments', ['appointment_id' => $a->appointment_id, 'end_time' => "$day 11:15:00"]);
    }

    public function test_moving_needs_a_login(): void
    {
        $this->patchJson('/api/calendar/appointments/A001', ['start_time' => '2030-01-01 10:00'])->assertUnauthorized();
    }

    /**
     * The same page's other tab: GET /calendar/ward. It takes no vet and no
     * room — the dropdowns are not drawn while it is open — and answers with
     * the stays that were in the building during the week.
     */
    public function test_the_ward_week_answers_with_the_stays_that_were_in(): void
    {
        $records = app(RecordService::class);
        $patient = $this->makePatient();
        $cage = $records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
        $records->create('hospitalizations', ['patient_id' => $patient->patient_id, 'cage_id' => $cage,
            'admitted_at' => '2026-10-17 20:00', 'reason' => 'Γαστρεντερίτιδα', 'status' => 'in']);
        // Over and done with before that week began.
        $records->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'admitted_at' => '2026-10-01 09:00', 'reason' => 'Παρακολούθηση',
            'status' => 'discharged', 'discharged_at' => '2026-10-03 11:00']);

        $r = $this->api()->getJson('/api/calendar/ward?week=2026-10-22');

        $r->assertOk();
        $r->assertJsonPath('monday', '2026-10-19');
        $r->assertJsonCount(1, 'stays');
        $r->assertJsonPath('stays.0.patient', 'Λούνα');
        $r->assertJsonPath('stays.0.cage', 'Κλουβί 1');
        $r->assertJsonPath('stays.0.admitted_at', '2026-10-17 20:00');
        $r->assertJsonPath('stays.0.discharged_at', null);
    }

    public function test_the_ward_week_needs_a_login(): void
    {
        $this->getJson('/api/calendar/ward?week=2026-10-22')->assertUnauthorized();
    }

    /**
     * The ward's own drag [248][249]: PATCH /calendar/stays/{id} with one end
     * of a stay that is still on. The hour the clinic typed rides along with
     * the day, which is the whole of why the browser sends a stamp and not a
     * date.
     */
    public function test_dragging_a_stay_sets_the_day_it_came_in(): void
    {
        $records = app(RecordService::class);
        $patient = $this->makePatient();
        $id = $records->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'admitted_at' => '2026-10-20 03:15', 'reason' => 'Παρακολούθηση', 'status' => 'in'])['id'];

        $this->api()->patchJson("/api/calendar/stays/$id", ['admitted_at' => '2026-10-22 03:15'])->assertOk()
            ->assertJsonPath('data.admitted_at', '2026-10-22 03:15:00')
            ->assertJsonPath('data.status', 'in');
        $this->api()->patchJson('/api/calendar/stays/Y999', ['admitted_at' => '2026-10-22 03:15'])->assertNotFound();
        $this->api()->patchJson("/api/calendar/stays/$id", ['admitted_at' => 'the day before'])->assertStatus(422);
    }

    /**
     * The other end writes the day the animal is **expected** out [249] — a
     * plan, and a plain date with no hour — and only while the stay is on:
     * once the animal has gone home both of its days are facts of record, and
     * the grid will not touch them.
     */
    public function test_the_other_end_sets_the_day_it_is_expected_out(): void
    {
        $records = app(RecordService::class);
        $patient = $this->makePatient();
        $id = $records->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'admitted_at' => '2026-10-19 09:00', 'reason' => 'Παρακολούθηση', 'status' => 'in'])['id'];

        $this->api()->patchJson("/api/calendar/stays/$id", ['expected_discharge' => '2026-10-23'])->assertOk()
            ->assertJsonPath('data.expected_discharge', '2026-10-23')
            ->assertJsonPath('data.discharged_at', null)
            ->assertJsonPath('data.status', 'in');
        // And it is what was **written**, not only what was answered: the whole
        // stored row goes back with the save, so the status, the reason and the
        // hour it came in are still the clinic's own words afterwards.
        $after = $records->show('hospitalizations', $id)['data'];
        $this->assertSame(['in', '2026-10-23', '2026-10-19 09:00:00', 'Παρακολούθηση'],
            [$after['status'], $after['expected_discharge'], $after['admitted_at'], $after['reason']]);
        // A day before the day it came in is the table's own refusal.
        $this->api()->patchJson("/api/calendar/stays/$id", ['expected_discharge' => '2026-10-18'])->assertStatus(422);
        $this->api()->patchJson("/api/calendar/stays/$id", ['expected_discharge' => 'friday'])->assertStatus(422);

        // Sent home: neither end moves any more.
        $records->update('hospitalizations', $id, ['status' => 'discharged', 'discharged_at' => '2026-10-21 11:00']
            + $records->show('hospitalizations', $id)['data']);
        $this->api()->patchJson("/api/calendar/stays/$id", ['expected_discharge' => '2026-10-24'])->assertStatus(409);
        $this->api()->patchJson("/api/calendar/stays/$id", ['admitted_at' => '2026-10-20 09:00'])->assertStatus(409);
    }

    /**
     * A stay dragged onto days where its cage already has somebody in it is
     * **saved** and said, exactly as an appointment dropped into a taken room
     * is: two kittens in one cage is a real thing.
     */
    public function test_a_stay_dragged_into_a_full_cage_is_saved_and_said(): void
    {
        $records = app(RecordService::class);
        $cage = $records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
        $first = $this->makePatient();
        $second = $this->create('patients', ['owner_id' => $first->owner_id, 'name' => 'Μίλο',
            'species_id' => $this->speciesId('Dog')]);
        $records->create('hospitalizations', ['patient_id' => $first->patient_id, 'cage_id' => $cage,
            'admitted_at' => '2026-10-19 09:00', 'reason' => 'Παρακολούθηση', 'status' => 'in']);
        $other = $records->create('hospitalizations', ['patient_id' => $second->patient_id, 'cage_id' => $cage,
            'admitted_at' => '2026-10-20 09:00', 'reason' => 'Παρακολούθηση', 'status' => 'in'])['id'];

        $r = $this->api()->patchJson("/api/calendar/stays/$other", ['admitted_at' => '2026-10-21 09:00']);

        $r->assertOk()->assertJsonPath('data.admitted_at', '2026-10-21 09:00:00');
        $this->assertStringContainsString('Κλουβί 1', (string) $r->json('warnings.0'));
    }

    public function test_dragging_a_stay_needs_a_login(): void
    {
        $this->patchJson('/api/calendar/stays/Y001', ['admitted_at' => '2026-10-22 09:00'])->assertUnauthorized();
    }
}
