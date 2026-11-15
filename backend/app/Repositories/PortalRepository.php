<?php

namespace App\Repositories;

use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What an animal's owner reads in the portal: their own pets, appointments,
 * reminders, visits, the prescriptions written for them and the files a vet
 * has shared with them — at every clinic that lists their address.
 *
 * This is the one place in VetPal that reads **across** clinics on purpose,
 * so it is written to say so. It does not go through App\Support\Tenant,
 * because there is no one clinic to be in; instead every query is narrowed by
 * theirs() to the (clinic, owner) pairs App\Support\PortalOwner worked out
 * from the signed-in address, comparing **both** halves of the key — codes
 * repeat between clinics, so a clinic alone or an owner code alone means
 * nothing. Tables that carry no owner_id (appointments, visits, occurrences,
 * files) are narrowed through a join to patients, which does.
 *
 * Tenant::on is still the join rule here: it matches the key and the user_id
 * on both sides and adds no clinic of its own, so a link can never be
 * followed into another practice's records.
 *
 * Everything here reads. The portal writes nothing into a clinic's records,
 * and has no method that could.
 */
class PortalRepository
{
    /** The pet's own columns the portal shows (its medical record is its visits). */
    private const PET_COLUMNS = ['p.user_id', 'p.patient_id', 'p.name', 'p.sex', 'p.date_of_birth',
        'p.microchip', 'p.color', 'p.sterilized', 'p.died_on', 'p.rabies_vaccinated_on', 'p.passport_number'];

    /**
     * Which clinics list this address, and as which owner. The clinic comes
     * along with it: the portal groups everything by practice, and an owner
     * wanting to ask something is given its name and address to write to.
     *
     * Outside the tenant like the two token lookups that already exist
     * (App\Repositories\OwnerEmailRepository::byToken) and for the same
     * reason: whoever is asking belongs to no clinic, and the address is the
     * only thing that can find the rows.
     *
     * $openOnly leaves out a clinic that is deactivated or whose cancelled
     * subscription has run out — what the portal shows. Without it every
     * clinic counts, which is the question "does this account still belong to
     * anybody?" (App\Services\PortalAccountService).
     *
     * @return array<int, object>
     */
    public function ownersByEmail(string $email, bool $openOnly = true): array
    {
        return DB::table('owners as o')
            ->join('users as u', 'u.id', '=', 'o.user_id')
            ->where('o.email', $email)
            ->when($openOnly, fn (Builder $q) => $q->where('u.active', true)
                ->where(fn (Builder $w) => $w->whereNull('u.ends_at')->orWhere('u.ends_at', '>', now())))
            ->orderBy('u.name')->orderBy('o.owner_id')
            ->select('o.user_id', 'o.owner_id', 'o.name', 'o.email',
                'u.name as clinic', 'u.email as clinic_email', 'u.locale as clinic_locale')
            ->get()->all();
    }

    /**
     * Their pets, clinic by clinic: the species and breed as the clinic wrote
     * them (names are the clinic's data and are never translated), and whether
     * there is a photo to show.
     *
     * @return array<int, object>
     */
    public function pets(PortalOwner $who): array
    {
        return $this->theirs(DB::table('patients as p'), 'p', $who)
            ->leftJoin('species as s', fn ($j) => Tenant::on($j, 's.species_id', 'p.species_id'))
            ->leftJoin('breeds as b', fn ($j) => Tenant::on($j, 'b.breed_id', 'p.breed_id'))
            ->orderBy('p.name')->orderBy('p.patient_id')
            ->select([...self::PET_COLUMNS, 's.name as species', 'b.name as breed'])
            ->selectSub(fn (Builder $q) => $q->from('attachments as a')->selectRaw('max(a.id)')
                ->whereColumn('a.user_id', 'p.user_id')->whereColumn('a.patient_id', 'p.patient_id')
                ->where('a.kind', 'photo'), 'photo_id')
            ->get()->all();
    }

    /** One pet of theirs, or null — which is every answer to a code that is not theirs. */
    public function pet(PortalOwner $who, int $clinicId, string $patientId): ?object
    {
        return $this->theirs(DB::table('patients as p'), 'p', $who->at($clinicId))
            ->leftJoin('species as s', fn ($j) => Tenant::on($j, 's.species_id', 'p.species_id'))
            ->leftJoin('breeds as b', fn ($j) => Tenant::on($j, 'b.breed_id', 'p.breed_id'))
            ->where('p.patient_id', $patientId)
            ->select([...self::PET_COLUMNS, 's.name as species', 'b.name as breed',
                'p.breed_note', 'p.hereditary_conditions'])
            ->selectSub(fn (Builder $q) => $q->from('attachments as a')->selectRaw('max(a.id)')
                ->whereColumn('a.user_id', 'p.user_id')->whereColumn('a.patient_id', 'p.patient_id')
                ->where('a.kind', 'photo'), 'photo_id')
            ->first();
    }

    /**
     * Their appointments, with the pet and the vet named. Cancelled ones are
     * left out — an owner was told it is off, and a list of things that are
     * not happening is not a diary.
     *
     * The room is deliberately not among the columns: an owner is told a pet,
     * a day and an hour, never a room (SKILLS §2), so the portal says no more
     * than a message would.
     *
     * @param  bool  $ahead  from this moment on (ascending), or the ones gone by (newest first)
     * @return array<int, object>
     */
    public function appointments(PortalOwner $who, ?string $patientId, bool $ahead, int $limit): array
    {
        $now = now()->format('Y-m-d H:i:s');

        return $this->ofTheirPets(DB::table('appointments as x'), 'x', $who, $patientId)
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'x.veterinarian_id'))
            ->where('x.status', '!=', 'cancelled')
            ->where('x.start_time', $ahead ? '>=' : '<', $now)
            ->orderBy('x.start_time', $ahead ? 'asc' : 'desc')->orderBy('x.appointment_id')
            ->limit($limit)
            ->select('x.user_id', 'x.appointment_id', 'x.patient_id', 'p.name as patient',
                'x.start_time', 'x.end_time', 'x.status', 'x.reason', 'v.name as vet')
            ->get()->all();
    }

    /**
     * The reminders their pets are due — the dated occurrences, which is what
     * a reminder means to an owner, with the reminder's own title.
     *
     * From today on: today still counts, as it does everywhere a reminder is
     * judged (App\Support\Notifiable).
     *
     * @return array<int, object>
     */
    public function dueReminders(PortalOwner $who, ?string $patientId, int $limit): array
    {
        return $this->ofTheirPets(DB::table('notifications as n'), 'n', $who, $patientId)
            ->join('reminders as r', fn ($j) => Tenant::on($j, 'r.reminder_id', 'n.reminder_id'))
            ->where('n.due_date', '>=', now()->format('Y-m-d'))
            ->orderBy('n.due_date')->orderBy('p.name')->orderBy('n.id')
            ->limit($limit)
            ->select('n.user_id', 'n.id', 'n.due_date', 'n.patient_id', 'p.name as patient', 'r.title')
            ->get()->all();
    }

    /**
     * Their pets' visits, newest first: what the clinic found and what it did.
     *
     * clinical_history.notes is not among the columns and is not to be added:
     * that is where a clinic writes to itself.
     *
     * @return array<int, object>
     */
    public function visits(PortalOwner $who, ?string $patientId, int $limit): array
    {
        return $this->ofTheirPets(DB::table('clinical_history as h'), 'h', $who, $patientId)
            ->orderByDesc('h.visit_date')->orderByDesc('h.record_id')
            ->limit($limit)
            ->select('h.user_id', 'h.record_id', 'h.patient_id', 'p.name as patient', 'h.visit_date',
                'h.weight_kg', 'h.complaint', 'h.diagnosis', 'h.treatment')
            ->get()->all();
    }

    /**
     * Their pets' prescriptions, newest first — the documents their vet wrote
     * for them, which they are the ones entitled to hold.
     *
     * prescriptions.notes is not among the columns and is not to be added, for
     * the same reason a visit's notes are not: that is where a clinic writes to
     * itself. What is meant for the owner is on the medicines — the dose, the
     * course and the warnings (prescriptionItems() below).
     *
     * @return array<int, object>
     */
    public function prescriptions(PortalOwner $who, ?string $patientId, int $limit): array
    {
        return $this->ofTheirPets(DB::table('prescriptions as r'), 'r', $who, $patientId)
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'r.veterinarian_id'))
            ->orderByDesc('r.issued_on')->orderByDesc('r.prescription_id')
            ->limit($limit)
            ->select('r.user_id', 'r.prescription_id', 'r.patient_id', 'p.name as patient',
                'r.issued_on', 'r.valid_until', 'r.cascade_use',
                // The vet by name, or the name the prescription kept of one since
                // deleted: who signed it is part of the document.
                DB::raw('COALESCE(v.name, r.veterinarian_name) as vet'))
            ->get()->all();
    }

    /**
     * The medicines on prescriptions **already read** by prescriptions() above:
     * $keys are the (user_id, prescription_id) pairs of those rows, so these
     * lines are of documents whose owner has already been proved. Narrowed on
     * both halves all the same, and an empty set matches nothing rather than
     * everything — the one mistake this class could make.
     *
     * @param  array<int, array{user_id: int, prescription_id: string}>  $keys
     * @return array<int, object>
     */
    public function prescriptionItems(array $keys, int $limit): array
    {
        $query = DB::table('prescription_items as i');
        if ($keys === []) {
            return []; // nothing to ask about
        }
        $query->where(function (Builder $w) use ($keys) {
            foreach ($keys as $key) {
                $w->orWhere(fn (Builder $one) => $one
                    ->where('i.user_id', $key['user_id'])
                    ->where('i.prescription_id', $key['prescription_id']));
            }
        });

        // Not here: what the clinic keeps for itself (notes), what it stocked it
        // from (product_id) and the tick that copied it into the animal's
        // medications. What the owner is handed is what the medicine is and how
        // to give it.
        return $query->orderBy('i.user_id')->orderBy('i.prescription_id')->orderBy('i.item_id')
            ->limit($limit)
            ->select('i.user_id', 'i.prescription_id', 'i.item_id', 'i.medicine', 'i.form', 'i.strength',
                'i.quantity', 'i.dose', 'i.frequency', 'i.route', 'i.days', 'i.warnings', 'i.withdrawal_period')
            ->get()->all();
    }

    /**
     * The files a vet has shared with them (attachments.shared_at), newest
     * first. A file nobody shared is not here, and a photo never is: the
     * pet's picture is shown as its picture.
     *
     * @return array<int, object>
     */
    public function sharedFiles(PortalOwner $who, ?string $patientId, int $limit): array
    {
        return $this->ofTheirPets(DB::table('attachments as a'), 'a', $who, $patientId)
            ->whereNotNull('a.shared_at')->where('a.kind', '!=', 'photo')
            ->orderByRaw('COALESCE(a.document_date, DATE(a.created_at)) DESC')->orderByDesc('a.id')
            ->limit($limit)
            ->select('a.user_id', 'a.id', 'a.patient_id', 'p.name as patient', 'a.kind', 'a.title',
                'a.document_date', 'a.original_name', 'a.mime', 'a.size', 'a.shared_at', 'a.created_at',
                // A DICOM study is many images and one line of the list, and its
                // own viewer reads them in order: the portal shows a shared study
                // exactly as the clinic's own card does.
                'a.study_uid', 'a.series_uid', 'a.instance_number', 'a.modality', 'a.body_part')
            ->get()->all();
    }

    /**
     * One shared file of theirs, with its storage path, to stream it. Null is
     * every other answer — a file of another clinic, of another client of the
     * same clinic, or one whose sharing has been taken back since the page was
     * drawn.
     */
    public function findSharedFile(PortalOwner $who, int $id): ?object
    {
        return $this->ofTheirPets(DB::table('attachments as a'), 'a', $who, null)
            ->where('a.id', $id)->whereNotNull('a.shared_at')->where('a.kind', '!=', 'photo')
            ->select('a.id', 'a.path', 'a.mime', 'a.original_name', 'a.size')
            ->first();
    }

    /**
     * One of their pets' photo, to show it beside its name. The photo is not
     * a shared file — it is the picture of the animal, which its owner gave
     * or agreed to — so it is read by the pet rather than by the tick.
     */
    public function petPhoto(PortalOwner $who, int $clinicId, string $patientId): ?object
    {
        return $this->ofTheirPets(DB::table('attachments as a'), 'a', $who->at($clinicId), $patientId)
            ->where('a.kind', 'photo')
            ->orderByDesc('a.id')
            ->select('a.id', 'a.path', 'a.mime', 'a.original_name', 'a.size')
            ->first();
    }

    /**
     * A table of the clinics' own, narrowed to this reader's pairs: the clinic
     * **and** the owner, every time.
     *
     * An empty set of pairs matches nothing rather than everything — an empty
     * nested where() would add no SQL at all, which would hand the asker every
     * clinic's records. It is the one mistake this class could make, so it is
     * made impossible here instead of being left to the callers.
     *
     * @param  string  $alias  a table carrying user_id and owner_id
     */
    private function theirs(Builder $query, string $alias, PortalOwner $who): Builder
    {
        $pairs = $who->pairs();
        if ($pairs === []) {
            // No row can match: ids are positive.
            return $query->where("$alias.user_id", -1);
        }

        return $query->where(function (Builder $w) use ($alias, $pairs) {
            foreach ($pairs as $pair) {
                $w->orWhere(fn (Builder $one) => $one
                    ->where("$alias.user_id", $pair['user_id'])
                    ->where("$alias.owner_id", $pair['owner_id']));
            }
        });
    }

    /**
     * The same, for a table that hangs off a patient rather than an owner: the
     * join to patients is what carries the owner, and Tenant::on keeps both
     * halves of the link equal, so the clinic can't be crossed on the way.
     *
     * @param  string  $alias  a table carrying user_id and patient_id
     */
    private function ofTheirPets(Builder $query, string $alias, PortalOwner $who, ?string $patientId): Builder
    {
        $query = $query->join('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', "$alias.patient_id"))
            ->when($patientId !== null, fn (Builder $q) => $q->where("$alias.patient_id", $patientId));

        return $this->theirs($query, 'p', $who);
    }
}
