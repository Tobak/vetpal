<?php

namespace App\Repositories;

use App\Repositories\Concerns\NamesSpecies;
use App\Support\Tenant;

/**
 * What the three printed sheets are read from — the statements an owner signs,
 * an animal's clinical history and the report of one hospitalization
 * (App\Services\DocumentService).
 *
 * None is one table: a statement names the owner **and** the animals the
 * clinic holds for them, a history is every visit, stay, prescription and
 * home medication of one animal, and a stay's report is the stay, the animal
 * it was about and every line of its monitoring sheet — each with the names of
 * the records it points at. So it is a handful of reads across the clinic
 * rather than a dozen from the browser, exactly as
 * App\Repositories\PrescriptionRepository is for its own sheet.
 *
 * Nothing here writes. All of it is the clinic's own: every query goes through
 * App\Support\Tenant, which puts the user into the where clause and into every
 * join, so a code that belongs to another clinic answers nothing — and every
 * join is a **left** one, because each of those links is one the database only
 * clears (the Registry's 'keeps_name'): a visit whose vet has since been
 * deleted still prints, under the name the row kept of them.
 */
class DocumentRepository
{
    use NamesSpecies;

    /**
     * The animals this owner has, oldest record first, with what each one is
     * named by on paper: its species, its breed and its microchip.
     *
     * @return array<int, array<string, mixed>>
     */
    public function petsOf(string $ownerId): array
    {
        return self::rows(Tenant::table('patients as p')
            ->leftJoin('species as s', fn ($j) => Tenant::on($j, 's.species_id', 'p.species_id'))
            ->leftJoin('breeds as b', fn ($j) => Tenant::on($j, 'b.breed_id', 'p.breed_id'))
            ->where('p.owner_id', $ownerId)
            ->orderBy('p.name')
            ->select('p.patient_id', 'p.name', 'p.sex', 'p.date_of_birth', 'p.died_on', 'p.microchip',
                'p.breed_note', 'p.sterilized', ...self::speciesAndBreed())
            ->get()->all());
    }

    /**
     * One animal with everything the head of its history says: what it is, how
     * it is identified, what the national registry records about it, and whose
     * it is — the owner's name and address among them, a history being a
     * document about an animal *of* somebody.
     */
    public function patient(string $patientId): ?object
    {
        return Tenant::table('patients as p')
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->leftJoin('species as s', fn ($j) => Tenant::on($j, 's.species_id', 'p.species_id'))
            ->leftJoin('breeds as b', fn ($j) => Tenant::on($j, 'b.breed_id', 'p.breed_id'))
            ->where('p.patient_id', $patientId)
            ->select([
                'p.patient_id', 'p.name', 'p.sex', 'p.date_of_birth', 'p.died_on', 'p.color', 'p.microchip',
                'p.breed_note', 'p.sterilized', 'p.sterilized_on', 'p.passport_number', 'p.rabies_vaccinated_on',
                'p.serious_disease', 'p.serious_disease_other', 'p.disease_tested_on', 'p.antibody_titer',
                'p.hereditary_conditions', 'p.special_features', 'p.special_role',
                ...self::speciesAndBreed(),
                'o.owner_id', 'o.name as owner', 'o.address as owner_address', 'o.municipality as owner_municipality',
                'o.postal_code as owner_postal_code', 'o.phone as owner_phone', 'o.email as owner_email',
                'o.vat_number as owner_vat_number',
            ])
            ->first();
    }

    /**
     * The animal's visits, newest first — the order its own list and its card
     * read them in, and the order a history is cut at ($limit): what is left
     * off is the oldest, never the last thing that was done.
     *
     * @return array<int, array<string, mixed>>
     */
    public function visits(string $patientId, int $limit): array
    {
        return self::rows(Tenant::table('clinical_history as h')
            ->where('h.patient_id', $patientId)
            ->orderByDesc('h.visit_date')->orderByDesc('h.record_id')
            ->limit($limit)
            ->select('h.record_id', 'h.visit_date', 'h.weight_kg', 'h.complaint', 'h.diagnosis', 'h.treatment', 'h.notes')
            ->get()->all());
    }

    /**
     * What it takes, or took, at home: the medications of this animal, the
     * ones running now first (an empty end date is the ongoing one).
     *
     * @return array<int, array<string, mixed>>
     */
    public function medications(string $patientId, int $limit): array
    {
        return self::rows(Tenant::table('medications as t')
            ->leftJoin('clinical_history as h', fn ($j) => Tenant::on($j, 'h.record_id', 't.record_id'))
            ->where('t.patient_id', $patientId)
            ->orderByDesc('t.start_date')->orderByDesc('t.medication_id')
            ->limit($limit)
            ->select('t.medication_id', 't.drug', 't.dose', 't.frequency', 't.route', 't.start_date', 't.end_date',
                't.notes', 'h.visit_date as visit_date')
            ->get()->all());
    }

    /**
     * The prescriptions written for it, newest first, with the vet who signed
     * each one — by name, or by the name the row kept of a vet since deleted.
     *
     * @return array<int, array<string, mixed>>
     */
    public function prescriptions(string $patientId, int $limit): array
    {
        return self::rows(Tenant::table('prescriptions as r')
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'r.veterinarian_id'))
            ->where('r.patient_id', $patientId)
            ->orderByDesc('r.issued_on')->orderByDesc('r.prescription_id')
            ->limit($limit)
            ->select('r.prescription_id', 'r.issued_on', 'r.valid_until', 'r.cascade_use',
                'v.name as vet', 'r.veterinarian_name')
            ->get()->all());
    }

    /**
     * The medicines on those prescriptions, in the order they were written.
     * An empty set of prescriptions asks nothing at all rather than binding a
     * list that would match everything.
     *
     * @param  array<int, string>  $prescriptionIds
     * @return array<int, array<string, mixed>>
     */
    public function prescribedMedicines(array $prescriptionIds): array
    {
        if ($prescriptionIds === []) {
            return [];
        }

        return self::rows(Tenant::table('prescription_items')
            ->whereIn('prescription_id', $prescriptionIds)
            ->orderBy('prescription_id')->orderBy('item_id')
            ->select('item_id', 'prescription_id', 'medicine', 'strength', 'form', 'quantity',
                'dose', 'frequency', 'route', 'days')
            ->get()->all());
    }

    /**
     * The times it was kept in the clinic, newest first, with the cage it was
     * in and the vet who looked after it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function stays(string $patientId, int $limit): array
    {
        return self::rows(Tenant::table('hospitalizations as y')
            ->leftJoin('cages as c', fn ($j) => Tenant::on($j, 'c.cage_id', 'y.cage_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'y.veterinarian_id'))
            ->where('y.patient_id', $patientId)
            ->orderByDesc('y.admitted_at')->orderByDesc('y.stay_id')
            ->limit($limit)
            ->select('y.stay_id', 'y.admitted_at', 'y.discharged_at', 'y.status', 'y.reason',
                'y.instructions', 'y.discharge_notes', 'y.notes', 'c.name as cage', 'y.cage_name',
                'v.name as vet', 'y.veterinarian_name')
            ->get()->all());
    }

    /**
     * One stay, for the report printed of it: the stay's own columns and the
     * names of the three things it points at — the cage, the vet and the visit
     * it belongs to — each read through the name the stay **kept** of it
     * (COALESCE), as the history's own list of stays is.
     *
     * The animal and its owner are deliberately **not** here: `patient()`
     * above already reads exactly that head for the history sheet, and the
     * report asks it of the stay's `patient_id`. Two sheets heading themselves
     * from one query rather than from two select lists that drift.
     *
     * A visit's own name is its date (the Registry's 'display'), so the kept
     * name is a date too and the COALESCE reads the same either way.
     */
    public function stay(string $stayId): ?object
    {
        return Tenant::table('hospitalizations as y')
            ->leftJoin('cages as c', fn ($j) => Tenant::on($j, 'c.cage_id', 'y.cage_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'y.veterinarian_id'))
            ->leftJoin('clinical_history as h', fn ($j) => Tenant::on($j, 'h.record_id', 'y.record_id'))
            ->where('y.stay_id', $stayId)
            ->select('y.stay_id', 'y.patient_id', 'y.patient_name', 'y.admitted_at', 'y.discharged_at',
                'y.expected_discharge', 'y.status', 'y.reason', 'y.instructions', 'y.discharge_notes',
                'y.notes', 'y.cage_id', 'y.veterinarian_id', 'y.record_id')
            ->selectRaw('COALESCE(c.name, y.cage_name) as cage')
            ->selectRaw('COALESCE(v.name, y.veterinarian_name) as vet')
            ->selectRaw('COALESCE(h.visit_date, y.record_name) as visit')
            ->first();
    }

    /**
     * The monitoring sheet of one stay — every line of it, the hand that wrote
     * each one by name, and the four columns the stay's own card leaves off
     * (the weight, the urine, the faeces and the line's notes): a report is
     * read whole, where a card is read between rounds.
     *
     * **Newest first and capped**, like every part of a history and for the
     * same reason: what a cut leaves off is then the oldest check and never
     * the last one taken. The report turns them back the other way up
     * (App\Services\DocumentService::stay), a sheet on paper being read down
     * its own hours.
     *
     * @return array<int, array<string, mixed>>
     */
    public function checks(string $stayId, int $limit): array
    {
        return self::rows(Tenant::table('hospital_entries as e')
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'e.veterinarian_id'))
            ->where('e.stay_id', $stayId)
            ->orderByDesc('e.checked_at')->orderByDesc('e.sheet_id')
            ->limit($limit)
            ->select('e.sheet_id', 'e.checked_at', 'e.temperature_c', 'e.pulse_bpm', 'e.respiration_bpm',
                'e.spo2_pct', 'e.weight_kg', 'e.food', 'e.urine', 'e.faeces', 'e.given', 'e.notes')
            ->selectRaw('COALESCE(v.name, e.veterinarian_name) as vet')
            ->get()->all());
    }

    /**
     * Rows as arrays, which is what every payload here is built from.
     *
     * @param  array<int, object>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function rows(array $rows): array
    {
        return array_map(fn (object $row) => (array) $row, $rows);
    }
}
