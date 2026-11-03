<?php

namespace Tests\Feature\Models;

use App\Models\Appointment;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class RoomTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_every_clinic_starts_with_one_room(): void
    {
        $this->seedClinic();

        $this->assertSame(['W001'], Room::query()->pluck('room_id')->all());
    }

    public function test_loads_its_appointments_and_an_appointment_names_its_room(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $surgery = $this->create('rooms', ['name' => 'Χειρουργείο']);
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00',
            'status' => 'scheduled', 'room_id' => $surgery->room_id]);

        $this->assertCount(1, Room::find($surgery->room_id)->appointments);
        $this->assertSame('Χειρουργείο', Appointment::find($appointment->appointment_id)->room->name);
    }

    /** Deleting a room leaves its appointments standing, in none ('set null'). */
    public function test_a_deleted_room_leaves_its_appointments(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $surgery = $this->create('rooms', ['name' => 'Χειρουργείο']);
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00',
            'status' => 'scheduled', 'room_id' => $surgery->room_id]);

        Room::find($surgery->room_id)->delete();

        $left = Appointment::find($appointment->appointment_id);
        $this->assertNotNull($left);
        // Both halves of the link are cleared: the code and the copy of the user
        // beside it (App\Support\Tenant::CLEARED_LINKS).
        $this->assertNull($left->room_id);
        $this->assertNull($left->room_user_id);
    }
}
