<?php

namespace App\Repositories;

use App\Repositories\Concerns\NamesSpecies;
use App\Support\Tenant;

/**
 * Prescriptions: the medicines on one, and everything the printed sheet has to
 * say — which is more than the prescription's own row holds. The law asks for
 * the owner's name and address and the vet's licence number (Reg. (EU) 2019/6
 * art. 105(5)), and those live on the owner's and the vet's records, so the
 * document is one read across five tables rather than five reads from the
 * browser.
 *
 * All of it is the clinic's own: every query goes through App\Support\Tenant,
 * which puts the user into the where clause and into every join, so a code
 * that belongs to another clinic answers nothing.
 */
class PrescriptionRepository
{
    use NamesSpecies;

    /**
     * The medicines on a prescription, in the order they were written.
     *
     * @return array<int, array<string, mixed>>
     */
    public function items(string $prescriptionId): array
    {
        return array_map(fn (object $row) => (array) $row, Tenant::table('prescription_items')
            ->where('prescription_id', $prescriptionId)
            ->orderBy('item_id')
            ->get()->all());
    }

    /** Whether any medicine on it is an antimicrobial — what its validity turns on. */
    public function hasAntimicrobial(string $prescriptionId): bool
    {
        return Tenant::table('prescription_items')
            ->where('prescription_id', $prescriptionId)
            ->where('antimicrobial', 'yes')
            ->exists();
    }

    /**
     * One prescription with the records the sheet names: the animal (its
     * species, breed and microchip), its owner (name, address, phone, ΑΦΜ) and
     * the vet who signed it (name, licence number). Null if there is no such
     * prescription in this clinic.
     *
     * Left joins throughout, because every one of those links is one the
     * database only clears: a prescription whose pet has since been deleted
     * still prints, under the name it kept (the Registry's 'keeps_name').
     */
    public function document(string $prescriptionId): ?object
    {
        return Tenant::table('prescriptions as r')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->leftJoin('species as s', fn ($j) => Tenant::on($j, 's.species_id', 'p.species_id'))
            ->leftJoin('breeds as b', fn ($j) => Tenant::on($j, 'b.breed_id', 'p.breed_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 'r.veterinarian_id'))
            ->where('r.prescription_id', $prescriptionId)
            ->select([
                'r.prescription_id', 'r.issued_on', 'r.valid_until', 'r.cascade_use', 'r.state_code', 'r.notes',
                'r.patient_id', 'r.patient_name', 'r.veterinarian_id', 'r.veterinarian_name', 'r.record_id',
                'p.name as patient', 'p.microchip', 'p.sex', 'p.date_of_birth', 'p.color', 'p.breed_note',
                ...self::speciesAndBreed(),
                'o.owner_id', 'o.name as owner', 'o.address as owner_address', 'o.municipality as owner_municipality',
                'o.postal_code as owner_postal_code', 'o.phone as owner_phone', 'o.vat_number as owner_vat_number',
                'v.name as vet', 'v.license_number as vet_license_number', 'v.specialty as vet_specialty',
            ])
            ->first();
    }
}
