<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordSaved;
use App\Listeners\RegenerateNotifications;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class RegenerateNotificationsTest extends TestCase
{
    public function test_regenerates_only_for_reminders(): void
    {
        $service = Mockery::mock(NotificationService::class);
        $service->shouldReceive('regenerate')->once()->with('R001');
        $listener = new RegenerateNotifications($service);

        $listener->handle(new RecordSaved('reminders', 'R001'));
        $listener->handle(new RecordSaved('patients', 'P001'));
    }

    public function test_listens_to_record_saved(): void
    {
        Event::fake();
        Event::assertListening(RecordSaved::class, RegenerateNotifications::class);
    }
}
