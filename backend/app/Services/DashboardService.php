<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\User;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Support\Registry;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Record counts, the next scheduled appointments from a chosen date (today's
 * from the current hour on), and the reminders' notifications due within a
 * week of it, and the materials running low or expiring.
 */
class DashboardService
{
    private const UPCOMING = 10;

    public function __construct(private RecordRepository $records, private AppointmentRepository $appointments,
        private NotificationService $notifications, private StockService $stock, private StorageService $storage) {}

    /**
     * @param  string  $date  Y-m-d: list scheduled appointments from that day on; today from the current hour on if empty or invalid
     * @param  ?User  $user  the signed-in account, for how full its space is; left out when there is none
     * @return array{date: string, counts: array<string, int>, upcoming: array, notifications: array, stock: array, storage?: array}
     */
    public function summary(string $date = '', ?User $user = null): array
    {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $from || $from->format('Y-m-d') !== $date) {
            $from = CarbonImmutable::now()->startOfDay()->toDateTimeImmutable();
        }
        $counts = [];
        foreach (array_keys(Registry::TABLES) as $table) {
            $counts[$table] = $this->records->count($table);
        }
        $upcoming = $this->appointments->upcoming($this->listFrom($from), self::UPCOMING)
            ->map(fn (Appointment $a) => [
                'id' => $a->appointment_id,
                'start_time' => $a->start_time->format('Y-m-d H:i'),
                'patient' => $a->patient?->name,
                'reason' => $a->reason,
                'vet' => $a->veterinarian?->name,
                // When the owner was told about it, per channel (null: not yet).
                'sms_sent_at' => $a->sms_sent_at?->format('Y-m-d H:i'),
                'email_sent_at' => $a->email_sent_at?->format('Y-m-d H:i'),
            ])->all();

        return [
            'date' => $from->format('Y-m-d'), 'counts' => $counts, 'upcoming' => $upcoming,
            'notifications' => $this->notifications->shownOn(CarbonImmutable::instance($from)),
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
