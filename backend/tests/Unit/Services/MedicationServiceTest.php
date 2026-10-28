<?php

namespace Tests\Unit\Services;

use App\Services\MedicationService;
use Tests\TestCase;

class MedicationServiceTest extends TestCase
{
    public function test_it_must_end_after_it_starts(): void
    {
        app()->setLocale('en');
        $rules = new MedicationService;
        $refused = ['«Until» must be after «start»'];

        $this->assertSame($refused, $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => '2026-10-19']));
        $this->assertSame($refused, $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => '2026-10-20'])); // not even the same day
        $this->assertSame([], $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => '2026-10-21']));   // the next day is the shortest course
        $this->assertSame([], $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => null]));           // ongoing
        $this->assertSame([], $rules->rowErrors([]));
    }
}
