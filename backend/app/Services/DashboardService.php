<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\User;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Support\Notifiable;
use App\Support\Registry;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Record counts, the next scheduled appointments from a chosen date (today's
 * from the current hour on), and the reminders' notifications due within a
 * week of it, and the materials running low or expiring.
 *
 * It also carries what the dashboard's two «tell everyone» buttons would send
 * from that day (`notify`), counted by the very rules that would send it.
 *
 * Filtered to one vet (the dashboard's «All vets» dropdown), the two lists —
 * and the two buttons with them — hold only that doctor's: their scheduled
 * appointments and the occurrences of the reminders that name them. The record
 * counts, the space and the materials are the clinic's own and never one
 * doctor's, so they stay as they are.
 */
class DashboardService
{
    private const UPCOMING = 10;

    public function __construct(private RecordRepository $records, private AppointmentRepository $appointments,
        private NotificationService $notifications, private StockService $stock, private StorageService $storage,
        private NotifyService $notify) {}

    /**
     * @param  string  $date  Y-m-d: list scheduled appointments from that day on; today from the current hour on if empty or invalid
     * @param  ?User  $user  the signed-in account, for how full its space is; left out when there is none
     * @param  ?string  $vetId  only this vet's appointments and reminders; all of them when empty
     * @return array{date: string, counts: array<string, int>, upcoming: array, notifications: array, stock: array, notify: array, vet: string|null, storage?: array}
     */
    public function summary(string $date = '', ?User $user = null, ?string $vetId = null): array
    {
        $vet = $vetId ?: null;
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $from || $from->format('Y-m-d') !== $date) {
            $from = CarbonImmutable::now()->startOfDay()->toDateTimeImmutable();
        }
        $counts = [];
        foreach (array_keys(Registry::TABLES) as $table) {
            $counts[$table] = $this->records->count($table);
        }
        $upcoming = $this->appointments->upcoming($this->listFrom($from), self::UPCOMING, $vet)
            ->map(fn (Appointment $a) => [
                'id' => $a->appointment_id,
                'start_time' => $a->start_time->format('Y-m-d H:i'),
                // By code as well as by name: the dashboard links to the patient's card.
                'patient_id' => $a->patient?->patient_id,
                'patient' => $a->patient?->name,
                'reason' => $a->reason,
                'vet' => $a->veterinarian?->name,
                // Whether the owner can be told at all: not about a time that has gone,
                // not without an email or a mobile number to reach them on, and not at an
                // address the owner hasn't confirmed.
                'can_sms' => Notifiable::can('sms', $a->start_time->format('Y-m-d H:i'), $a->patient?->owner?->email, $a->patient?->owner?->email_confirmed_as, $a->patient?->owner?->phone),
                'can_email' => Notifiable::can('email', $a->start_time->format('Y-m-d H:i'), $a->patient?->owner?->email, $a->patient?->owner?->email_confirmed_as, $a->patient?->owner?->phone),
                // Whether the channel reaches this owner at all: no mobile, no SMS icon.
                'reach_sms' => Notifiable::reaches('sms', $a->patient?->owner?->email, $a->patient?->owner?->phone),
                'reach_email' => Notifiable::reaches('email', $a->patient?->owner?->email, $a->patient?->owner?->phone),
                // An address only waiting to be confirmed: the button says so.
                'email_unconfirmed' => Notifiable::hasEmail($a->patient?->owner?->email)
                    && ! Notifiable::byEmail($a->patient?->owner?->email, $a->patient?->owner?->email_confirmed_as),
                // When the owner was told about it, per channel (null: not yet).
                'sms_sent_at' => $a->sms_sent_at?->format('Y-m-d H:i'),
                'email_sent_at' => $a->email_sent_at?->format('Y-m-d H:i'),
            ])->all();

        return [
            'date' => $from->format('Y-m-d'), 'counts' => $counts, 'upcoming' => $upcoming,
            // The vet the lists are filtered to, as the server read it: the dropdown
            // then shows what is actually listed, not what was asked for.
            'vet' => $vet,
            'notifications' => $this->notifications->shownOn(CarbonImmutable::instance($from), $vet),
            // What the two «tell everyone» buttons would send from this day, so each
            // says so before it is pressed (App\Services\NotifyService::pending).
            'notify' => $this->notify->pending($from->format('Y-m-d'), $vet),
            'stock' => $this->stock->alerts(CarbonImmutable::instance($from)),
            ...($user === null ? [] : ['storage' => $this->storage->summary($user)]),
        ];
    }

    /**
     * Today's appointments start at the current hour, so the hours already gone
     * drop off the list; another day's start at midnight.
     */
    private function listFrom(DateTimeImmutable $day): DateTimeInterface
    {
        $now = CarbonImmutable::now();

        return $day->format('Y-m-d') === $now->format('Y-m-d') ? $now->startOfHour() : $day;
    }
}
