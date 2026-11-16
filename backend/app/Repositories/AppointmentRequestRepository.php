<?php

namespace App\Repositories;

use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Appointment requests, read from both sides of the fence.
 *
 * The owner's side is the portal's: narrowed to the (clinic, owner) pairs
 * their address resolved to, through the very same rule every other portal
 * query uses (Concerns\NarrowsToOwner) — both halves of the key, always, and
 * an empty set of pairs matching nothing rather than everything.
 *
 * The clinic's side is an ordinary tenant query (App\Support\Tenant), like
 * every other read of its own records.
 *
 * It is a repository of its own rather than more of PortalRepository because
 * that class says of itself that it writes nothing and must go on being able
 * to: the portal creates exactly one kind of row — a **request**, which is
 * the owner's ask and not a record of anything the clinic did. The insert
 * itself goes through RecordRepository::insertWithNewId inside Tenant::act
 * (App\Services\AppointmentRequestService), so a request is numbered and
 * keyed exactly as a record the clinic typed would be.
 *
 * Nothing here updates through a join. The portal's writes are proved first
 * by a narrowed **read** and then made by a plain conditional UPDATE on
 * (user_id, request_id, status) — one statement, every value bound, and
 * still exactly-once however many times a button is pressed.
 */
class AppointmentRequestRepository
{
    use Concerns\NarrowsToOwner;

    /** What the portal shows of a request, and what the clinic's dashboard needs. */
    private const COLUMNS = ['r.user_id', 'r.request_id', 'r.patient_id', 'r.patient_name',
        'r.preferred_date', 'r.second_date', 'r.part_of_day', 'r.urgency', 'r.reason',
        'r.status', 'r.appointment_id', 'r.requested_at', 'r.answered_at'];

    /**
     * The reader's own requests, newest first — every clinic's, or one pet's.
     *
     * The pet's name comes off the patient row, and off the name the request
     * **kept** where that pet has since been deleted: a request outlives what
     * it was about, as an appointment does.
     *
     * @return array<int, object>
     */
    public function forOwner(PortalOwner $who, ?string $patientId, int $limit): array
    {
        return $this->ofTheirPets(DB::table('appointment_requests as r'), 'r', $who, $patientId)
            ->orderByDesc('r.requested_at')->orderByDesc('r.request_id')
            ->limit($limit)
            ->select([...self::COLUMNS, DB::raw('coalesce(p.name, r.patient_name) as patient')])
            ->get()->all();
    }

    /**
     * How many of their asks that clinic has not answered yet — the cap that
     * keeps the portal from being a way to fill a practice's queue.
     *
     * $at is one clinic's pair alone (PortalOwner::at), so an owner at three
     * practices is counted at each of them separately.
     */
    public function countPending(PortalOwner $at): int
    {
        return $this->ofTheirPets(DB::table('appointment_requests as r'), 'r', $at, null)
            ->where('r.status', 'pending')
            ->count();
    }

    /**
     * One of theirs by its code, or null — which is every answer to a code
     * that is not theirs.
     */
    public function findForOwner(PortalOwner $at, string $id): ?object
    {
        return $this->ofTheirPets(DB::table('appointment_requests as r'), 'r', $at, null)
            ->where('r.request_id', $id)
            ->select([...self::COLUMNS, DB::raw('coalesce(p.name, r.patient_name) as patient')])
            ->first();
    }

    /**
     * The owner taking an ask back, once its being theirs has been proved by
     * findForOwner above. 'pending' is in the where, so a second press
     * withdraws nothing and is told so — exactly as spending a one-time link
     * is one statement.
     *
     * Returns whether this call was the one that changed it.
     */
    public function withdraw(int $clinicId, string $id, string $when): bool
    {
        return DB::table('appointment_requests')
            ->where('user_id', $clinicId)
            ->where('request_id', $id)
            ->where('status', 'pending')
            ->update(['status' => 'withdrawn', 'answered_at' => $when]) > 0;
    }

    /* ------------------------------------------------- the clinic's own side */

    /**
     * The clinic's queue: what it has not answered, soonest day first. The pet
     * and its owner come with it, since a request is read as «Λούνα —
     * Μαρία Παπαδοπούλου» and never as a code.
     *
     * @return array<int, object>
     */
    public function pending(int $limit): array
    {
        return Tenant::table('appointment_requests as r')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->where('r.status', 'pending')
            ->orderBy('r.preferred_date')->orderBy('r.request_id')
            ->limit($limit)
            ->select([...self::COLUMNS, 'p.name as patient', 'o.name as owner', 'o.phone as owner_phone'])
            ->get()->all();
    }

    /** How many the clinic has not answered, for the dashboard's headline. */
    public function pendingCount(): int
    {
        return Tenant::table('appointment_requests as r')->where('r.status', 'pending')->count();
    }

    /**
     * One animal's unanswered asks, soonest day first — what an appointment's
     * own card may connect itself to.
     *
     * A request whose pet has been deleted is not among them and cannot be:
     * it keeps the **name** of the animal and not the link, which is enough
     * to read the ask by and not enough to say whose appointment would answer
     * it (the Registry's 'keeps_name'). A null `patient_id` would otherwise
     * match every other row that has lost its pet, so the empty code is
     * refused before the query rather than bound into it.
     *
     * @return array<int, object>
     */
    public function pendingForPatient(string $patientId, int $limit): array
    {
        if ($patientId === '') {
            return [];
        }

        return Tenant::table('appointment_requests as r')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->where('r.status', 'pending')
            ->where('r.patient_id', $patientId)
            ->orderBy('r.preferred_date')->orderBy('r.request_id')
            ->limit($limit)
            // The pet by name, as `find` and `pending` read it: one shape of row
            // comes out of this class however it was asked for.
            ->select([...self::COLUMNS, DB::raw('coalesce(p.name, r.patient_name) as patient')])
            ->get()->all();
    }

    /**
     * The ask this appointment was booked as, if it answered one.
     *
     * The link is kept on the **request** and nowhere else, which is why this
     * reads backwards from the appointment instead of the appointment
     * carrying a column of its own: one row says what became of one ask, and
     * a second copy of that on the other side could disagree with it.
     */
    public function bookedAs(string $appointmentId): ?object
    {
        if ($appointmentId === '') {
            return null;
        }

        return Tenant::table('appointment_requests as r')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->where('r.appointment_id', $appointmentId)
            ->select([...self::COLUMNS, DB::raw('coalesce(p.name, r.patient_name) as patient')])
            ->first();
    }

    /** One of the clinic's own by its code, or null. */
    public function find(string $id): ?object
    {
        return Tenant::table('appointment_requests as r')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->where('r.request_id', $id)
            ->select([...self::COLUMNS, DB::raw('coalesce(p.name, r.patient_name) as patient')])
            ->first();
    }

    /**
     * The clinic answering one: booked (with the appointment it became) or
     * declined. Conditional on it still being pending, so two people pressing
     * at once answer it once; returns whether this call was the one.
     *
     * Tenant::links adds the user copy of the appointment link, which is what
     * lets the database clear it if that appointment is ever deleted.
     */
    public function answer(string $id, string $status, ?string $appointmentId, string $when): bool
    {
        $values = Tenant::links('appointment_requests', [
            'status' => $status, 'appointment_id' => $appointmentId, 'answered_at' => $when,
        ]);

        return Tenant::table('appointment_requests')
            ->where('request_id', $id)
            ->where('status', 'pending')
            ->update($values) > 0;
    }
}
