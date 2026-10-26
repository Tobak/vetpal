<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** The dated notifications generated from reminders. */
class NotificationRepository
{
    private const INSERT_CHUNK = 1000;

    /** Replace all notifications of a reminder with one per date (in one transaction). */
    public function replaceForReminder(string $reminderId, string $patientId, array $dates): void
    {
        DB::transaction(function () use ($reminderId, $patientId, $dates) {
            Tenant::table('notifications')->where('reminder_id', $reminderId)->delete();
            foreach (array_chunk($dates, self::INSERT_CHUNK) as $chunk) {
                DB::table('notifications')->insert(array_map(
                    fn ($date) => Tenant::row('notifications', ['reminder_id' => $reminderId, 'patient_id' => $patientId, 'due_date' => $date]), $chunk));
            }
        });
    }

    /** Due dates of a reminder's notifications, ascending. */
    public function datesFor(string $reminderId): array
    {
        return Tenant::table('notifications')->where('reminder_id', $reminderId)->orderBy('due_date')->pluck('due_date')->all();
    }

    /**
     * Notifications due between two dates (inclusive), with the reminder's
     * title and notes, the pet and its owner, by due date. `number` is the
     * notification's place among its reminder's (1 = the first date) and
     * `total` how many the reminder has.
     *
     * @return array<int, object>
     */
    public function dueBetween(string $from, string $to): array
    {
        return Tenant::table('notifications as n')
            ->join('reminders as r', fn ($j) => Tenant::on($j, 'r.reminder_id', 'n.reminder_id'))
            ->join('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'n.patient_id'))
            ->join('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->whereBetween('n.due_date', [$from, $to])
            ->orderBy('n.due_date')->orderBy('p.name')->orderBy('n.id')
            ->select('n.id', 'n.due_date', 'n.reminder_id', 'r.title', 'r.notes', 'n.patient_id',
                'p.name as patient', 'o.name as owner', 'o.phone as owner_phone')
            ->selectSub(fn ($q) => $q->from('notifications as s')->selectRaw('count(*)')
                ->whereColumn('s.user_id', 'n.user_id')->whereColumn('s.reminder_id', 'n.reminder_id')->whereColumn('s.due_date', '<=', 'n.due_date'), 'number')
            ->selectSub(fn ($q) => $q->from('notifications as t')->selectRaw('count(*)')
                ->whereColumn('t.user_id', 'n.user_id')->whereColumn('t.reminder_id', 'n.reminder_id'), 'total')
            ->get()->all();
    }
}
