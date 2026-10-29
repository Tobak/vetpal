<?php

namespace App\Listeners;

use App\Events\RecordSaved;
use App\Repositories\NotifyRepository;
use App\Repositories\RecordRepository;
use App\Support\Registry;

/**
 * A record the owner was told about, saved as something else: the stamps
 * saying they were told are dropped, so the calendar and the dashboard offer
 * to tell them again rather than showing a tick for a message about a time
 * that has changed since.
 *
 * Which fields count is the table's own business (Registry 'notify' =>
 * 'retell': an appointment's start and its patient), and the comparison is
 * against the row as it was before the save, which RecordService hands over
 * for exactly these tables.
 */
class ForgetNotified
{
    public function __construct(private NotifyRepository $rows, private RecordRepository $records) {}

    public function handle(RecordSaved $event): void
    {
        $notify = Registry::get($event->table)['notify'] ?? [];
        // No 'before' row means a new record: there is nothing the owner was told about yet.
        if (empty($notify['retell']) || ! $event->before) {
            return;
        }
        $saved = $this->records->find($event->table, $event->id) ?? [];
        foreach ($notify['retell'] as $field) {
            if (($saved[$field] ?? null) !== ($event->before[$field] ?? null)) {
                $this->rows->forget($notify['about'], $event->id);

                return;
            }
        }
    }
}
