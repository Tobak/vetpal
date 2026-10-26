<?php

namespace Tests\Unit\Events;

use App\Events\RecordDeleted;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RecordDeletedTest extends TestCase
{
    public function test_carries_the_record_and_the_files_to_remove(): void
    {
        Event::fake([RecordDeleted::class]);
        RecordDeleted::dispatch('owners', 'O001', ['attachments/a.pdf']);
        Event::assertDispatched(RecordDeleted::class, fn (RecordDeleted $e) => [$e->table, $e->id, $e->files] === ['owners', 'O001', ['attachments/a.pdf']]);
    }
}
