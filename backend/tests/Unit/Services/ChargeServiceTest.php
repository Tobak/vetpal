<?php

namespace Tests\Unit\Services;

use App\Services\ChargeService;
use Tests\TestCase;

class ChargeServiceTest extends TestCase
{
    public function test_a_charge_is_on_a_visit_or_an_appointment_but_only_one(): void
    {
        app()->setLocale('en');
        $rules = new ChargeService;

        $this->assertSame([], $rules->rowErrors(['record_id' => 'H001', 'appointment_id' => null]));
        $this->assertSame([], $rules->rowErrors(['record_id' => null, 'appointment_id' => 'A001']));
        $this->assertSame(['A charge is on a visit or an appointment, not both.'],
            $rules->rowErrors(['record_id' => 'H001', 'appointment_id' => 'A001']));
        $this->assertSame(['A charge needs a visit or an appointment.'],
            $rules->rowErrors(['record_id' => null, 'appointment_id' => null]));
        // An empty box is no parent either, and a partial update sees neither key.
        $this->assertSame(['A charge needs a visit or an appointment.'],
            $rules->rowErrors(['record_id' => '', 'appointment_id' => '']));
        $this->assertSame(['A charge needs a visit or an appointment.'], $rules->rowErrors([]));
    }
}
