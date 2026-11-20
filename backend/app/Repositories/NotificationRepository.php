<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** The dated notifications generated from reminders. */
class NotificationRepository
{
    private const INSERT_CHUNK = 1000;

    /**
     * Replace all notifications of a reminder with one per date (in one
     * transaction), keeping what the owner has already been told.
     *
     * The rows are thrown away and made again on every save of the reminder,
     * so the stamps are carried over by due date and patient: the occurrence
     * on a day the reminder still falls on, for the same pet, is the same
     * occurrence and the same owner, who was told about that day. One whose
     * date is gone takes its stamps with it, and so does every one of them
     * when the reminder is moved to another pet.
     */
    public function replaceForReminder(string $reminderId, string $patientId, array $dates): void
    {
        DB::transaction(function () use ($reminderId, $patientId, $dates) {
            $told = $this->toldPerDate($reminderId, $patientId);
            Tenant::table('notifications')->where('reminder_id', $reminderId)->delete();
            foreach (array_chunk($dates, self::INSERT_CHUNK) as $chunk) {
                DB::table('notifications')->insert(array_map(
                    fn ($date) => Tenant::row('notifications', ['reminder_id' => $reminderId, 'patient_id' => $patientId, 'due_date' => $date,
                        'sms_sent_at' => $told[$date]->sms_sent_at ?? null, 'email_sent_at' => $told[$date]->email_sent_at ?? null]), $chunk));
            }
        });
    }

    /**
     * When the owner was told about each of a reminder's dates, by date
     * (Y-m-d). Only the dates something was sent for are in it.
     *
     * The patient narrows it because the stamps are the *owner's*: a reminder
     * moved to another pet is a message to someone else, who has heard
     * nothing, so what was sent to the first owner is not carried over.
     *
     * @return array<string, object>
     */
    private function toldPerDate(string $reminderId, string $patientId): array
    {
        $rows = Tenant::table('notifications')->where('reminder_id', $reminderId)
            ->where('patient_id', $patientId)
            ->where(fn ($q) => $q->whereNotNull('sms_sent_at')->orWhereNotNull('email_sent_at'))
            ->get(['due_date', 'sms_sent_at', 'email_sent_at']);

        return $rows->keyBy('due_date')->all();
    }

    /** Due dates of a reminder's notifications, ascending. */
    public function datesFor(string $reminderId): array
    {
        return Tenant::table('notifications')->where('reminder_id', $reminderId)->orderBy('due_date')->pluck('due_date')->all();
    }

    /**
     * Notifications due between two dates (inclusive), with the reminder's
     * title, notes and vet, the pet and its owner, by due date. `number` is
     * the notification's place among its reminder's (1 = the first date) and
     * `total` how many the reminder has.
     *
     * The vet is optional, so it is joined on the left; on the reminder's own
     * user, which Tenant keeps equal to the link's copy of it.
     *
     * @return array<int, object>
     */
    public function dueBetween(string $from, string $to, ?string $vetId = null): array
    {
        return Tenant::table('notifications as n')
            ->join('reminders as r', fn ($j) => Tenant::on($j, 'r.reminder_id', 'n.reminder_id'))
            ->join('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'n.patient_id'))
            ->join('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'r.veterinarian_id'))
            ->whereBetween('n.due_date', [$from, $to])
            // The vet lives on the reminder, not on its occurrences.
            ->when($vetId !== null, fn ($q) => $q->where('r.veterinarian_id', $vetId))
            ->orderBy('n.due_date')->orderBy('p.name')->orderBy('n.id')
            ->select('n.id', 'n.due_date', 'n.reminder_id', 'r.title', 'r.notes', 'v.name as vet', 'n.patient_id',
                'p.name as patient', 'o.owner_id', 'o.name as owner', 'o.phone as owner_phone', 'o.email as owner_email',
                'o.email_confirmed_as as owner_confirmed_email', 'o.notify as owner_notify',
                'n.sms_sent_at', 'n.email_sent_at')
            ->selectSub(fn ($q) => $q->from('notifications as s')->selectRaw('count(*)')
                ->whereColumn('s.user_id', 'n.user_id')->whereColumn('s.reminder_id', 'n.reminder_id')->whereColumn('s.due_date', '<=', 'n.due_date'), 'number')
            ->selectSub(fn ($q) => $q->from('notifications as t')->selectRaw('count(*)')
                ->whereColumn('t.user_id', 'n.user_id')->whereColumn('t.reminder_id', 'n.reminder_id'), 'total')
            ->get()->all();
    }
}
