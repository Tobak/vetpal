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
     * The next scheduled appointments from $from on, optionally for one vet.
     *
     * @return Collection<int, Appointment>
     */
    public function upcoming(DateTimeInterface $from, int $limit, ?string $vetId = null): Collection
    {
        return $this->withNames()
            ->where('status', 'scheduled')
            ->where('start_time', '>=', $from->format('Y-m-d H:i:s'))
            ->when($vetId !== null, fn ($q) => $q->where('veterinarian_id', $vetId))
            ->orderBy('start_time')
            ->limit($limit)
            ->get();
    }

    private function withNames()
    {
        // The owner comes along for the notify buttons: whether an SMS or an email
        // could reach them at all (App\Support\Notifiable). The address they have
        // confirmed is part of that question, so it has to be fetched with the
        // address itself — left out, every owner reads as one who has confirmed
        // nothing and no email can be sent to anybody.
        return Appointment::query()->with([
            'patient:user_id,patient_id,name,owner_id',
            'patient.owner:user_id,owner_id,email,email_confirmed_as,phone',
            'veterinarian:veterinarian_id,name',
        ]);
    }
}
