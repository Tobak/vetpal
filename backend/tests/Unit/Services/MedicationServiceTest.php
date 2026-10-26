<?php

namespace Tests\Unit\Services;

use App\Services\MedicationService;
use Tests\TestCase;

class MedicationServiceTest extends TestCase
{
    public function test_it_cannot_end_before_it_starts(): void
    {
        app()->setLocale('en');
        $rules = new MedicationService;

        $this->assertSame(['«Until» can\'t be before «start»'], $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => '2026-10-19']));
        $this->assertSame([], $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => '2026-10-20'])); // a one-day course
        $this->assertSame([], $rules->rowErrors(['start_date' => '2026-10-20', 'end_date' => null]));      // ongoing
        $this->assertSame([], $rules->rowErrors([]));
    }
}
