<?php

namespace Tests\Unit\Events;

use App\Events\RecordSaved;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RecordSavedTest extends TestCase
{
    public function test_carries_the_table_and_id(): void
    {
        Event::fake([RecordSaved::class]);
        RecordSaved::dispatch('reminders', 'R001');
        Event::assertDispatched(RecordSaved::class, fn (RecordSaved $e) => $e->table === 'reminders' && $e->id === 'R001');
    }
}
