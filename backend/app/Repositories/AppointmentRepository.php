<?php

namespace App\Repositories;

use App\Models\Appointment;
use DateTimeInterface;
use Illuminate\Support\Collection;

/** Appointment queries that need their patient, vet and room. */
class AppointmentRepository
{
    /**
     * Appointments starting in [$from, $to), optionally for one vet and one
     * room, by start time.
     *
     * @return Collection<int, Appointment>
     */
    public function between(DateTimeInterface $from, DateTimeInterface $to, ?string $vetId, ?string $roomId = null): Collection
    {
        return $this->withNames()
            ->where('start_time', '>=', $from->format('Y-m-d H:i:s'))
            ->where('start_time', '<', $to->format('Y-m-d H:i:s'))
            ->when($vetId !== null, fn ($q) => $q->where('veterinarian_id', $vetId))
            ->when($roomId !== null, fn ($q) => $q->where('room_id', $roomId))
            ->orderBy('start_time')
            ->get();
    }

    /**
     * Scheduled appointments of one room overlapping [$from, $to), this one
     * aside: what makes booking the room a second time worth a word
     * (App\Services\AppointmentService).
     *
     * Half-open, so one ending at 10:30 and one starting at 10:30 don't clash;
     * a booking with no end is read as $assumed minutes long, exactly as the
     * calendar draws it.
     *
     * @return Collection<int, Appointment>
     */
    public function clashesIn(string $roomId, string $from, string $to, string $exceptId, int $assumed): Collection
    {
        return Appointment::query()
            ->with(['patient:user_id,patient_id,name'])
            ->where('room_id', $roomId)
            ->where('status', 'scheduled')
            ->where('appointment_id', '!=', $exceptId)
            ->where('start_time', '<', $to)
            ->whereRaw('COALESCE(`end_time`, `start_time` + INTERVAL ? MINUTE) > ?', [$assumed, $from])
            ->orderBy('start_time')
            ->get();
    }

    /**
     * **All** the scheduled appointments of [$from, $to], optionally for one
     * vet: the dashboard's Upcoming appointments, which is a window and not a
     * count [305] — the days «tell the owners» writes about
     * (App\Services\NotifyService::windows), both ends inclusive because the
     * caller names the last moment of the last day and not the midnight after
     * it.
     *
     * Uncapped, like the notifications beside it: a list that is bounded by
     * days can say how many it holds, and a clinic may not be told a message
     * will go to an owner whose row it cannot see.
     *
     * @return Collection<int, Appointment>
     */
    public function upcoming(DateTimeInterface $from, DateTimeInterface $to, ?string $vetId = null): Collection
    {
        return $this->withNames()
            ->where('status', 'scheduled')
            ->where('start_time', '>=', $from->format('Y-m-d H:i:s'))
            ->where('start_time', '<=', $to->format('Y-m-d H:i:s'))
            ->when($vetId !== null, fn ($q) => $q->where('veterinarian_id', $vetId))
            ->orderBy('start_time')
            ->get();
    }

    /**
     * How many appointments start in [$from, $to), by status — the dashboard's
     * count of a day's work and how far it has got: how many seen, how many
     * never came, how many still to come. Cancelled ones are left out: the
     * figure is what the clinic has to see to, not what its diary once held.
     * Half-open on the two moments that bound the day, as every period in the
     * app is, and never DATE(start_time), which no index can help with.
     *
     * @return array<string, int> status code => how many; a status with none is not in it
     */
    public function statusesBetween(string $from, string $to): array
    {
        return Appointment::query()
            ->where('status', '!=', 'cancelled')
            ->where('start_time', '>=', $from)
            ->where('start_time', '<', $to)
            ->groupBy('status')
            ->selectRaw('status, count(*) as n')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();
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
            // And whether they want to be written to at all (owners.notify).
            'patient.owner:user_id,owner_id,email,email_confirmed_as,phone,notify',
            // And the vet's address: whether the appointment can be sent to them as
            // a calendar invitation (App\Services\VetInviteService).
            'veterinarian:veterinarian_id,name,email',
            'room:room_id,name',
        ]);
    }
}
