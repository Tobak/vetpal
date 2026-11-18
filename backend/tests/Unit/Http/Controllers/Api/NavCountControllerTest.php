<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\NavCountController;
use App\Services\AppointmentRequestService;
use App\Services\HospitalizationService;
use Mockery;
use Tests\TestCase;

class NavCountControllerTest extends TestCase
{
    /**
     * Each number comes from its own feature's service, under the key the
     * browser draws the badge by (`NavCounts.TABLES` in
     * `frontend/src/app/core/nav-counts.ts`) — so a key renamed on one side
     * is a badge that silently draws nothing on the other.
     */
    public function test_it_names_each_count_by_its_table(): void
    {
        $requests = Mockery::mock(AppointmentRequestService::class);
        $requests->shouldReceive('waiting')->once()->andReturn(3);
        $ward = Mockery::mock(HospitalizationService::class);
        $ward->shouldReceive('inWard')->once()->andReturn(7);

        $response = (new NavCountController)($requests, $ward);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['appointment_requests' => 3, 'hospitalizations' => 7], $response->getData(true));
    }

    /** Nothing waiting and an empty ward are zeros and not an absent key. */
    public function test_nothing_to_count_is_still_two_numbers(): void
    {
        $requests = Mockery::mock(AppointmentRequestService::class);
        $requests->shouldReceive('waiting')->once()->andReturn(0);
        $ward = Mockery::mock(HospitalizationService::class);
        $ward->shouldReceive('inWard')->once()->andReturn(0);

        $this->assertSame(['appointment_requests' => 0, 'hospitalizations' => 0],
            (new NavCountController)($requests, $ward)->getData(true));
    }
}
