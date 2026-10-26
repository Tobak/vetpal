<?php

namespace App\Listeners;

use App\Events\RecordSaved;
use App\Services\NotificationService;

/** A saved reminder gets its notifications (re)generated. */
class RegenerateNotifications
{
    public function __construct(private NotificationService $notifications) {}

    public function handle(RecordSaved $event): void
    {
        if ($event->table === 'reminders') {
            $this->notifications->regenerate($event->id);
        }
    }
}
