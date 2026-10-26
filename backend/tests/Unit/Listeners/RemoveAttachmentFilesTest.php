<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordDeleted;
use App\Listeners\RemoveAttachmentFiles;
use App\Services\AttachmentService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class RemoveAttachmentFilesTest extends TestCase
{
    public function test_removes_the_files_of_a_deleted_record(): void
    {
        $service = Mockery::mock(AttachmentService::class);
        $service->shouldReceive('removeStoredFiles')->once()->with(['attachments/a.pdf']);
        (new RemoveAttachmentFiles($service))->handle(new RecordDeleted('patients', 'P001', ['attachments/a.pdf']));
    }

    public function test_only_files_under_attachments_are_touched(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/a.pdf', 'x');
        Storage::disk('local')->put('keep.txt', 'x');
        app(AttachmentService::class)->removeStoredFiles(['attachments/a.pdf', 'keep.txt', '../outside']);
        $this->assertSame(['keep.txt'], Storage::disk('local')->allFiles());
    }

    public function test_listens_to_record_deleted(): void
    {
        Event::fake();
        Event::assertListening(RecordDeleted::class, RemoveAttachmentFiles::class);
    }
}
