<?php

namespace Tests\Unit\Models;

use App\Models\Appointment;
use App\Models\Room;

class RoomTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Room, 'rooms', 'room_id');
    }

    public function test_relations(): void
    {
        $this->assertHasMany(new Room, 'appointments', Appointment::class, 'room_id');
    }
}
