<?php

namespace App\Repositories;

use App\Support\Tenant;

/**
 * The one appointment a vet is sent as a calendar invitation, with what the
 * invitation says (App\Services\VetInviteService), and the stamp saying who
 * it went to and when. Through Tenant: a clinic reads and marks its own
 * appointments and vets only.
 */
class VetInviteRepository
{
    /**
     * The appointment, its vet's name and address, who it was last sent to,
     * and what the event names: the pet, its owner and the room. Every join a
     * left one — a pet, a vet or a room tidied away leaves its name on the
     * appointment (the Registry's 'keeps_name'), and the appointment is still
     * there to be read.
     */
    public function find(string $id): ?object
    {
        return Tenant::table('appointments as a')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'a.patient_id'))
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'a.veterinarian_id'))
            ->leftJoin('rooms as w', fn ($j) => Tenant::on($j, 'w.room_id', 'a.room_id'))
            ->where('a.appointment_id', $id)
            ->select('a.appointment_id', 'a.start_time', 'a.end_time', 'a.status', 'a.reason',
                'a.vet_invited_at', 'a.vet_invited_to', 'a.vet_invited_name',
                'a.patient_name', 'p.name as patient', 'o.name as owner',
                'a.veterinarian_id', 'v.name as vet', 'v.email as vet_email',
                'a.room_name', 'w.name as room')
            ->first();
    }

    /** One of this clinic's vets, by name and address: who an appointment is about to be given to. */
    public function vet(string $id): ?object
    {
        return Tenant::table('veterinarians')->where('veterinarian_id', $id)->select('name', 'email')->first();
    }

    /** Sent: when, and to whom — the address and the name as they were. */
    public function stamp(string $id, string $at, string $to = '', string $name = ''): void
    {
        Tenant::table('appointments')->where('appointment_id', $id)
            ->update(['vet_invited_at' => $at, 'vet_invited_to' => $to === '' ? null : $to, 'vet_invited_name' => $name === '' ? null : $name]);
    }

    /** Withdrawn: no vet has it in their calendar any more. */
    public function clear(string $id): void
    {
        Tenant::table('appointments')->where('appointment_id', $id)
            ->update(['vet_invited_at' => null, 'vet_invited_to' => null, 'vet_invited_name' => null]);
    }
}
