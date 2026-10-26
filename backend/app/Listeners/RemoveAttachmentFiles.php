<?php

namespace App\Listeners;

use App\Events\RecordDeleted;
use App\Services\AttachmentService;

/** The database deletes attachment rows with their patient; this removes the files themselves. */
class RemoveAttachmentFiles
{
    public function __construct(private AttachmentService $attachments) {}

    public function handle(RecordDeleted $event): void
    {
        $this->attachments->removeStoredFiles($event->files);
    }
}
