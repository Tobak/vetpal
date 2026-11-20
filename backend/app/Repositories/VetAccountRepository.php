<?php

namespace App\Repositories;

use App\Support\Tenant;

/**
 * The clinic's vets as the logins they are [441] (App\Services\ClinicUserService):
 * a vet's name and address, read to invite them or link them to a login,
 * and the names of the vets the clinic's people sign in as. Through Tenant:
 * a clinic reads its own vets only.
 */
class VetAccountRepository
{
    /** One of this clinic's vets, by name and address. */
    public function vet(string $id): ?object
    {
        return Tenant::table('veterinarians')->where('veterinarian_id', $id)
            ->select('veterinarian_id', 'name', 'email')->first();
    }

    /**
     * The names of these vets, by code — those still there; a link to a vet
     * since deleted is read as no link at all.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Tenant::table('veterinarians')->whereIn('veterinarian_id', $ids)
            ->pluck('name', 'veterinarian_id')->map(fn ($name) => (string) $name)->all();
    }
}
