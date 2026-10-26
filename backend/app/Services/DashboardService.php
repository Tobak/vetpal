<?php

namespace App\Services;

use App\Models\Appointment;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Support\Registry;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Record counts, the next scheduled appointments from a chosen date, and the
 * reminders' notifications due within a week of it, and the materials
 * running low or expiring.
 */
class DashboardService
{
    private const UPCOMING = 10;

    public function __construct(private RecordRepository $records, private AppointmentRepository $appointments,
        private NotificationService $notifications, private StockService $stock) {}

    /**
     * @param  string  $date  Y-m-d: list scheduled appointments from that day on; today if empty or invalid
     * @return array{date: string, counts: array<string, int>, upcoming: array, notifications: array, stock: array}
     */
    public function summary(string $date = ''): array
    {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $from || $from->format('Y-m-d') !== $date) {
            $from = new DateTimeImmutable('today');
        }
        $counts = [];
        foreach (array_keys(Registry::TABLES) as $table) {
            $counts[$table] = $this->records->count($table);
        }
        $upcoming = $this->appointments->upcoming($from, self::UPCOMING)
            ->map(fn (Appointment $a) => [
                'id' => $a->appointment_id,
                'start_time' => $a->start_time->format('Y-m-d H:i'),
                'patient' => $a->patient?->name,
                'reason' => $a->reason,
                'vet' => $a->veterinarian?->name,
            ])->all();

        return [
            'date' => $from->format('Y-m-d'), 'counts' => $counts, 'upcoming' => $upcoming,
            'notifications' => $this->notifications->shownOn(CarbonImmutable::instance($from)),
            'stock' => $this->stock->alerts(CarbonImmutable::instance($from)),
        ];
    }
}
