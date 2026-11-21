<?php

namespace App\Repositories;

use App\Support\Tenant;

/**
 * The ward: who is in the clinic now, and the two questions a stay is checked
 * against when it is saved — is this animal already in, and what else is in
 * that cage.
 *
 * An ordinary tenant repository (App\Support\Tenant): every read is the
 * clinic's own records with both halves of every key matched, and all the SQL
 * of the feature is here.
 */
class HospitalizationRepository
{
    /** The status that makes a stay open: the animal is in the building. */
    public const OPEN = 'in';

    /**
     * The board — the open stays, the one that has been in longest first, with
     * everything the dashboard draws: the animal and whose it is, the cage, the
     * vet, when it came in, when it is expected out, and when it was last
     * looked at.
     *
     * The pet, the cage and the vet are **left** joined and read through the
     * name the stay kept of each (`COALESCE`), exactly as the controlled-drugs
     * register reads a use whose pet has been deleted
     * (App\Repositories\StockRepository::usedBetween): an animal in a cage does
     * not leave the board because its record was tidied up this morning.
     *
     * The last check is one grouped sub-select joined on, rather than a query
     * per row: a ward of twelve would otherwise be thirteen reads for one block
     * of the dashboard.
     *
     * @return array<int, object>
     */
    public function current(int $limit): array
    {
        $checks = Tenant::table('hospital_entries')
            ->groupBy('user_id', 'stay_id')
            ->select('user_id', 'stay_id')
            ->selectRaw('MAX(checked_at) as last_checked_at');

        return Tenant::table('hospitalizations as s')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 's.patient_id'))
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->leftJoin('cages as c', fn ($j) => Tenant::on($j, 'c.cage_id', 's.cage_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 's.veterinarian_id'))
            ->leftJoinSub($checks, 'e', fn ($j) => Tenant::on($j, 'e.stay_id', 's.stay_id'))
            ->where('s.status', self::OPEN)
            ->orderBy('s.admitted_at')->orderBy('s.stay_id')
            ->limit($limit)
            ->select('s.stay_id', 's.patient_id', 's.cage_id', 's.admitted_at', 's.expected_discharge', 's.reason',
                'o.name as owner', 'e.last_checked_at')
            ->selectRaw('COALESCE(p.name, s.patient_name) as patient')
            ->selectRaw('COALESCE(c.name, s.cage_name) as cage')
            ->selectRaw('COALESCE(v.name, s.veterinarian_name) as vet')
            ->get()->all();
    }

    /**
     * Every stay that was **in the building** at any moment of [$from, $to) —
     * the week the calendar's ward tab draws, where an appointment's week is
     * read off one column.
     *
     * A stay is not an hour but a **span**, so the week it belongs to is not
     * the week it started in: an animal admitted in October and still in is on
     * every week's board until it goes home. That is the whole of the test —
     * it began before the week ended, and it had not ended before the week
     * began. The generic list's «από … έως …» narrows the same way since [284]
     * (the Registry's `period_end`, `RecordRepository::paginate`), this having
     * been the reason it could not: it asked `admitted_at` alone and lost
     * exactly the animals that have been in longest. What is left here is the
     * board's own shape — the pet, the owner, the cage and the vet joined on,
     * ordered and capped for one week's drawing.
     *
     * An open stay has no end, so `discharged_at IS NULL` passes the second
     * half by itself.
     *
     * @return array<int, object>
     */
    public function overlapping(string $from, string $to, int $limit): array
    {
        return Tenant::table('hospitalizations as s')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 's.patient_id'))
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->leftJoin('cages as c', fn ($j) => Tenant::on($j, 'c.cage_id', 's.cage_id'))
            ->leftJoin('veterinarians as v', fn ($j) => Tenant::on($j, 'v.veterinarian_id', 's.veterinarian_id'))
            ->where('s.admitted_at', '<', $to)
            ->where(fn ($w) => $w->whereNull('s.discharged_at')->orWhere('s.discharged_at', '>=', $from))
            ->orderBy('s.admitted_at')->orderBy('s.stay_id')
            ->limit($limit)
            ->select('s.stay_id', 's.patient_id', 's.cage_id', 's.admitted_at', 's.discharged_at',
                's.expected_discharge', 's.reason', 's.status', 'o.name as owner')
            ->selectRaw('COALESCE(p.name, s.patient_name) as patient')
            ->selectRaw('COALESCE(c.name, s.cage_name) as cage')
            ->selectRaw('COALESCE(v.name, s.veterinarian_name) as vet')
            ->get()->all();
    }

    /** How many animals are in — the board's headline, one indexed count. */
    public function openCount(): int
    {
        return Tenant::table('hospitalizations')->where('status', self::OPEN)->count();
    }

    /**
     * How many of them are **overdue**: still in after the day they were
     * expected out (before `$today`, `Y-m-d`) — the list's «Overdue for
     * discharge» section, counted for the dashboard. An empty day is never overdue.
     */
    public function overdueCount(string $today): int
    {
        return Tenant::table('hospitalizations')->where('status', self::OPEN)
            ->where('expected_discharge', '<', $today)->count();
    }

    /**
     * How many animals **still in hospital** were in on one day — the
     * dashboard's figure for the day it is reading [242]. A stay that has
     * ended is not counted on any day: the figure is the ward as it stands.
     *
     * An open stay lasts, as the calendar's bar draws it (`wardRows` in
     * `pages/calendar-page.ts`), from its admission to today, or on to its
     * «Expected out» where that is later. So it is in on a day it was admitted
     * before the end of (`$before`, the next midnight) — and, on a day still to
     * come (`$plannedTo`, that day), only where it is expected out that day or
     * after.
     */
    public function countInOn(string $before, ?string $plannedTo): int
    {
        $query = Tenant::table('hospitalizations')->where('status', self::OPEN)->where('admitted_at', '<', $before);
        if ($plannedTo !== null) {
            $query->where('expected_discharge', '>=', $plannedTo);
        }

        return $query->count();
    }

    /**
     * Another open stay of the same animal, this one aside: what makes a second
     * admission a refusal (App\Services\HospitalizationService). One animal
     * cannot be in two cages, and a clinic that admitted the same dog twice
     * would be reading two boards.
     */
    public function openFor(string $patientId, string $exceptStayId): ?object
    {
        return Tenant::table('hospitalizations')
            ->where('patient_id', $patientId)
            ->where('status', self::OPEN)
            ->where('stay_id', '!=', $exceptStayId)
            ->orderBy('admitted_at')
            ->select('stay_id', 'admitted_at')
            ->first();
    }

    /**
     * The other animals in a cage, this stay aside: what makes putting a second
     * one in it worth a word rather than a refusal — two kittens in one cage is
     * a real thing, as a room booked twice over is.
     *
     * @return array<int, object>
     */
    /**
     * Who is in each of these cages **now** — every open stay naming one of
     * them, the animal that has been in longest first.
     *
     * This is what the cages' own list draws in its «In it now» column (the
     * Registry's 'occupant' on `cages`, App\Services\HospitalizationService::
     * occupants), and it is **one** read for the whole page of cages, as the
     * related counts are: a list of twenty cages is one query, never twenty.
     * A cage may hold two — the warner allows it — so the rows are grouped by
     * `cage_id` on the way out rather than here.
     *
     * The animal comes by the name the stay kept of it where the pet itself
     * has been deleted (`COALESCE`), exactly as the board reads one: a cage is
     * not empty because a record was tidied up this morning.
     *
     * @param  string[]  $cageIds
     * @return array<int, object>
     */
    public function openInCages(array $cageIds): array
    {
        return Tenant::table('hospitalizations as s')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 's.patient_id'))
            ->whereIn('s.cage_id', $cageIds)
            ->where('s.status', self::OPEN)
            ->orderBy('s.admitted_at')->orderBy('s.stay_id')
            ->select('s.cage_id', 's.stay_id', 's.admitted_at')
            ->selectRaw('COALESCE(p.name, s.patient_name) as patient')
            ->get()->all();
    }

    public function openInCage(string $cageId, string $exceptStayId): array
    {
        return Tenant::table('hospitalizations as s')
            ->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 's.patient_id'))
            ->where('s.cage_id', $cageId)
            ->where('s.status', self::OPEN)
            ->where('s.stay_id', '!=', $exceptStayId)
            ->orderBy('s.admitted_at')
            ->select('s.stay_id', 's.admitted_at')
            ->selectRaw('COALESCE(p.name, s.patient_name) as patient')
            ->get()->all();
    }
}
