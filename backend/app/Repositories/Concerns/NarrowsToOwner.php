<?php

namespace App\Repositories\Concerns;

use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Database\Query\Builder;

/**
 * Narrowing a query to the (clinic, owner) pairs a signed-in portal reader
 * resolved to (App\Support\PortalOwner) — the portal's whole answer to the
 * question App\Support\Tenant answers for a clinic.
 *
 * It is a trait rather than two methods on one class because the portal now
 * has a second repository (App\Repositories\AppointmentRequestRepository, the
 * one place anything of the portal's writes), and the rule below must be the
 * **one** rule both obey. Copying it would be copying the single mistake this
 * code could make: an empty set of pairs that matches everything.
 */
trait NarrowsToOwner
{
    /**
     * A table of the clinics' own, narrowed to this reader's pairs: the clinic
     * **and** the owner, every time.
     *
     * An empty set of pairs matches nothing rather than everything — an empty
     * nested where() would add no SQL at all, which would hand the asker every
     * clinic's records. It is the one mistake this code could make, so it is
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
