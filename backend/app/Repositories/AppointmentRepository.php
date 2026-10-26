<?php

namespace App\Repositories;

use App\Models\Appointment;
use DateTimeInterface;
use Illuminate\Support\Collection;

/** Appointment queries that need their patient and vet. */
class AppointmentRepository
{
    /**
     * Appointments starting in [$from, $to), optionally for one vet, by start time.
     *
     * @return Collection<int, Appointment>
     */
    public function between(DateTimeInterface $from, DateTimeInterface $to, ?string $vetId): Collection
    {
        return $this->withNames()
            ->where('start_time', '>=', $from->format('Y-m-d H:i:s'))
            ->where('start_time', '<', $to->format('Y-m-d H:i:s'))
            ->when($vetId !== null, fn ($q) => $q->where('veterinarian_id', $vetId))
            ->orderBy('start_time')
            ->get();
    }

    /**
     * The next scheduled appointments from $from on.
     *
     * @return Collection<int, Appointment>
     */
    public function upcoming(DateTimeInterface $from, int $limit): Collection
    {
        return $this->withNames()
            ->where('status', 'scheduled')
            ->where('start_time', '>=', $from->format('Y-m-d H:i:s'))
            ->orderBy('start_time')
            ->limit($limit)
            ->get();
    }

    private function withNames()
    {
        return Appointment::query()->with(['patient:patient_id,name', 'veterinarian:veterinarian_id,name']);
    }
}
