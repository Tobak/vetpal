<?php

namespace Tests\Feature\Services;

use App\Services\AppointmentService;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Which bookings of one room really read as being in each other's way. */
class AppointmentServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private AppointmentService $service;

    private string $patient;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->service = app(AppointmentService::class);
        $this->patient = $this->makePatient()->patient_id;
    }

    /** A booking of the clinic's room, through the repository (no room: the first one). */
    private function book(string $start, ?string $end, array $over = []): array
    {
        return (array) $this->create('appointments', $over + ['patient_id' => $this->patient, 'room_id' => $this->roomId(),
            'start_time' => $start, 'end_time' => $end, 'status' => 'scheduled']);
    }

    public function test_an_overlapping_booking_of_the_same_room_is_worth_a_word(): void
    {
        $this->book('2026-11-02 10:00:00', '2026-11-02 10:30:00');
        $mine = $this->book('2026-11-02 10:15:00', '2026-11-02 11:00:00');

        $this->assertSame(['Room «Room 1» is taken 10:00–10:30 (Λούνα).'], $this->service->rowWarnings($mine));
    }

    /** Half-open: one ending where the next starts is not in its way. */
    public function test_touching_bookings_do_not_clash(): void
    {
        $this->book('2026-11-02 09:30:00', '2026-11-02 10:00:00');
        $this->book('2026-11-02 10:30:00', '2026-11-02 11:00:00');
        $mine = $this->book('2026-11-02 10:00:00', '2026-11-02 10:30:00');

        $this->assertSame([], $this->service->rowWarnings($mine));
    }

    public function test_a_booking_is_never_in_its_own_way(): void
    {
        $mine = $this->book('2026-11-02 10:00:00', '2026-11-02 10:30:00');

        $this->assertSame([], $this->service->rowWarnings($mine));
    }

    public function test_another_room_and_a_cancelled_booking_are_in_nobodys_way(): void
    {
        $surgery = $this->create('rooms', ['name' => 'Χειρουργείο']);
        $this->book('2026-11-02 10:00:00', '2026-11-02 10:30:00', ['room_id' => $surgery->room_id]);
        $this->book('2026-11-02 10:00:00', '2026-11-02 10:30:00', ['status' => 'cancelled']);
        $mine = $this->book('2026-11-02 10:10:00', '2026-11-02 10:20:00');

        $this->assertSame([], $this->service->rowWarnings($mine));
    }

    /** Neither booking has an end: each holds the room for the assumed half-hour. */
    public function test_bookings_without_an_end_clash_within_the_assumed_half_hour(): void
    {
        $this->book('2026-11-02 10:00:00', null);
        $this->assertSame(['Room «Room 1» is taken 10:00–10:30 (Λούνα).'],
            $this->service->rowWarnings($this->book('2026-11-02 10:20:00', null)));

        // …and not beyond it: half an hour later, the room is free again.
        $this->book('2026-11-02 13:30:00', null);
        $this->assertSame([], $this->service->rowWarnings($this->book('2026-11-02 14:00:00', null)));
    }

    /**
     * Every clinic numbers its rooms from W001, so the code alone would match
     * another clinic's room. The tenant is what keeps them apart.
     */
    public function test_another_clinics_booking_of_its_own_w001_is_never_in_the_way(): void
    {
        $other = $this->otherClinic();
        Tenant::act($other->id, function () {
            $patient = $this->makePatient();
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'room_id' => $this->roomId(),
                'start_time' => '2026-11-02 10:00:00', 'end_time' => '2026-11-02 11:00:00', 'status' => 'scheduled']);
        });

        // Our own W001 is empty at that hour, whatever theirs holds.
        $this->assertSame([], $this->service->rowWarnings($this->book('2026-11-02 10:15:00', '2026-11-02 10:45:00')));
    }

    /** The one thing a save really answers with: the row the service wrote. */
    public function test_a_saved_appointment_carries_the_warning_through_record_service(): void
    {
        $this->book('2026-11-02 10:00:00', '2026-11-02 10:30:00');
        $records = app(RecordService::class);
        $created = $records->create('appointments', ['patient_id' => $this->patient, 'start_time' => '2026-11-02T10:15',
            'end_time' => '2026-11-02T11:00', 'status' => 'scheduled']);

        // The room was not named: it took the clinic's first, and clashes there.
        $this->assertSame('W001', $created['data']['room_id']);
        $this->assertSame(['Room «Room 1» is taken 10:00–10:30 (Λούνα).'], $records->warnings('appointments', $created['data']));
    }
}
