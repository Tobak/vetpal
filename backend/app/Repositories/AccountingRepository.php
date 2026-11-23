<?php

namespace App\Repositories;

use App\Support\Tenant;

/**
 * The books: the sums behind the reports, and the rollups
 * App\Services\LedgerService keeps on an entry.
 *
 * Amounts are decimal(10,2) columns, so MySQL adds them exactly and hands the
 * sums back as strings; the service turns each into cents and divides once, as
 * App\Services\BillingService does, rather than adding floats.
 *
 * **What is still owed is always the arithmetic, never the status column.**
 * An entry's status is a Registry field, so the clinic can correct it by hand
 * (that is what «mark it as owed or paid» means) — which means it can also
 * disagree with the money. Lists show and filter by the column; every figure
 * here comes from `amount - paid_amount`, so no report can be wrong because
 * someone typed over a label. GREATEST(..., 0) keeps a deposit from eating
 * into another bill's debt.
 *
 * Everything goes through Tenant::table() and Tenant::on(), so a sum is always
 * one clinic's, and every date and code travels as a binding. The one
 * identifier built into SQL here is a column name, and every caller passes a
 * Registry field name (the rule App\Support\Registry::checkIdentifiers keeps).
 */
class AccountingRepository
{
    /** What is still owed on a row, never below zero. */
    private const OWED = 'GREATEST(amount - paid_amount, 0)';

    /**
     * What each kind came to between two dates (inclusive): the gross, the VAT
     * inside it, what has been paid and what is still owed of it.
     *
     * @return array<int, object>
     */
    public function totals(string $from, string $to): array
    {
        return Tenant::table('ledger_entries')
            ->whereBetween('entry_date', [$from, $to])
            ->groupBy('kind')
            ->selectRaw('kind, COALESCE(SUM(amount), 0) AS gross, COALESCE(SUM(vat_amount), 0) AS vat,'
                .' COALESCE(SUM(paid_amount), 0) AS paid, COALESCE(SUM('.self::OWED.'), 0) AS owed, COUNT(*) AS entries')
            ->get()->all();
    }

    /**
     * The gross and the VAT inside it per kind and category between two dates,
     * biggest first. The VAT comes along so the report can show what is left
     * of a category once the state's share is out of it.
     *
     * @return array<int, object>
     */
    public function byCategory(string $from, string $to): array
    {
        return Tenant::table('ledger_entries')
            ->whereBetween('entry_date', [$from, $to])
            ->groupBy('kind', 'category')
            ->orderBy('kind')->orderByRaw('SUM(amount) DESC')
            ->selectRaw('kind, category, COALESCE(SUM(amount), 0) AS gross,'
                .' COALESCE(SUM(vat_amount), 0) AS vat, COUNT(*) AS entries')
            ->get()->all();
    }

    /**
     * The gross and its VAT per month and kind between two dates, oldest month
     * first. DATE_FORMAT is the one month-grouping MySQL 8 and MariaDB both
     * have.
     *
     * @return array<int, object>
     */
    public function byMonth(string $from, string $to): array
    {
        return Tenant::table('ledger_entries')
            ->whereBetween('entry_date', [$from, $to])
            ->groupByRaw("DATE_FORMAT(entry_date, '%Y-%m'), kind")
            ->orderByRaw("DATE_FORMAT(entry_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(entry_date, '%Y-%m') AS month, kind, COALESCE(SUM(amount), 0) AS gross,"
                .' COALESCE(SUM(vat_amount), 0) AS vat')
            ->get()->all();
    }

    /**
     * What was actually taken in the period, by how it was paid — what the
     * person locking up wants to see. A written-off balance is left out: it
     * settles an entry without a cent changing hands.
     *
     * @return array<int, object>
     */
    public function paymentsByMethod(string $from, string $to): array
    {
        return Tenant::table('payments as p')
            ->join('ledger_entries as e', fn ($j) => Tenant::on($j, 'e.entry_id', 'p.entry_id'))
            ->whereBetween('p.paid_on', [$from, $to])->where('p.method', '!=', 'write_off')
            ->groupBy('e.kind', 'p.method')
            ->orderBy('e.kind')->orderBy('p.method')
            ->selectRaw('e.kind, p.method, COALESCE(SUM(p.amount), 0) AS taken, COUNT(*) AS payments')
            ->get()->all();
    }

    /**
     * The entries themselves between two dates, newest first, with the
     * debtor's name. Capped: a year of a busy clinic is not a page.
     *
     * @return array<int, object>
     */
    public function entries(string $from, string $to, int $limit): array
    {
        return Tenant::table('ledger_entries as e')
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'e.owner_id'))
            ->whereBetween('e.entry_date', [$from, $to])
            ->orderByDesc('e.entry_date')->orderBy('e.entry_id')
            ->limit($limit)
            ->select('e.entry_id', 'e.kind', 'e.entry_date', 'e.category', 'e.description', 'e.amount',
                'e.vat_amount', 'e.paid_amount', 'e.status', 'e.owner_id', 'e.record_id', 'e.appointment_id',
                'e.batch_id', 'o.name as owner')
            ->get()->all();
    }

    /**
     * What names the entries the books wrote themselves: the pet whose visit
     * or appointment was billed and the day of it, or the material and lot a
     * delivery was of. $ids: those entries, or null for every one this clinic
     * has (the dropdown a payment picks an entry from reads the lot).
     *
     * It is read so that an entry can be **said again** in whatever language
     * it is being read in (App\Services\LedgerService::descriptions), the
     * stored description being one language's words. An entry whose own record
     * has since been tidied up (every link here is ON DELETE SET NULL) is not
     * among these at all: there is nothing left to name it with, and the words
     * it was written with are what it keeps.
     *
     * @param  string[]|null  $ids
     * @return array<int, object>
     */
    public function entryParts(?array $ids = null): array
    {
        if ($ids !== null && ! $ids) {
            return [];
        }
        $query = Tenant::table('ledger_entries as e')
            ->leftJoin('clinical_history as h', fn ($j) => Tenant::on($j, 'h.record_id', 'e.record_id'))
            ->leftJoin('appointments as a', fn ($j) => Tenant::on($j, 'a.appointment_id', 'e.appointment_id'))
            ->leftJoin('patients as hp', fn ($j) => Tenant::on($j, 'hp.patient_id', 'h.patient_id'))
            ->leftJoin('patients as ap', fn ($j) => Tenant::on($j, 'ap.patient_id', 'a.patient_id'))
            ->leftJoin('stock_batches as b', fn ($j) => Tenant::on($j, 'b.batch_id', 'e.batch_id'))
            ->leftJoin('products as p', fn ($j) => Tenant::on($j, 'p.product_id', 'b.product_id'))
            // Only an entry the books wrote has anything to be said again.
            ->where(fn ($w) => $w->whereNotNull('e.record_id')
                ->orWhereNotNull('e.appointment_id')->orWhereNotNull('e.batch_id'));
        if ($ids !== null) {
            $query->whereIn('e.entry_id', $ids);
        }

        // The pet by name — or by the name the visit or the appointment **kept**
        // of it when it was deleted (the Registry's 'keeps_name'): what the money
        // was about is still «Επίσκεψη 2026-11-03 — Λούνα» once the pet has gone,
        // where the join alone would leave the entry named by its date only.
        return $query->select('e.entry_id', 'e.record_id', 'e.appointment_id', 'e.batch_id',
            'h.visit_date', 'a.start_time', 'b.lot_number', 'p.name as product')
            ->selectRaw('COALESCE(hp.name, h.patient_name) as visit_patient')
            ->selectRaw('COALESCE(ap.name, a.patient_name) as appointment_patient')
            ->get()->all();
    }

    /** How many entries the range really holds, when the list above was cut short. */
    public function countEntries(string $from, string $to): int
    {
        return Tenant::table('ledger_entries')->whereBetween('entry_date', [$from, $to])->count();
    }

    /**
     * What is still owed each way, whatever its date — a debt is owed now or
     * it is not, so this one is never between two dates.
     *
     * @return array<int, object>
     */
    public function outstanding(): array
    {
        return Tenant::table('ledger_entries')
            ->whereRaw('amount > paid_amount')
            ->groupBy('kind')
            ->selectRaw('kind, COALESCE(SUM('.self::OWED.'), 0) AS owed, COUNT(*) AS entries')
            ->get()->all();
    }

    /**
     * Owners who owe money, the oldest debt first: what they owe, the oldest
     * unpaid date, and how it is aged (within 30 days, 31–60, 61–90, over 90).
     * The boundaries arrive as dates the service worked out from today, so the
     * SQL only ever compares dates.
     *
     * @return array<int, object>
     */
    public function debtors(string $thirty, string $sixty, string $ninety): array
    {
        $owed = self::OWED;

        return Tenant::table('ledger_entries as e')
            ->join('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'e.owner_id'))
            ->where('e.kind', 'income')->whereRaw('e.amount > e.paid_amount')
            ->groupBy('e.owner_id', 'o.name', 'o.phone', 'o.email')
            ->orderBy('oldest')->orderBy('o.name')
            ->select('e.owner_id', 'o.name', 'o.phone', 'o.email')
            ->selectRaw("COALESCE(SUM($owed), 0) AS owed, MIN(e.entry_date) AS oldest, COUNT(*) AS entries")
            ->selectRaw("COALESCE(SUM(CASE WHEN e.entry_date >= ? THEN $owed ELSE 0 END), 0) AS owed_30", [$thirty])
            ->selectRaw("COALESCE(SUM(CASE WHEN e.entry_date < ? AND e.entry_date >= ? THEN $owed ELSE 0 END), 0) AS owed_60", [$thirty, $sixty])
            ->selectRaw("COALESCE(SUM(CASE WHEN e.entry_date < ? AND e.entry_date >= ? THEN $owed ELSE 0 END), 0) AS owed_90", [$sixty, $ninety])
            ->selectRaw("COALESCE(SUM(CASE WHEN e.entry_date < ? THEN $owed ELSE 0 END), 0) AS owed_older", [$ninety])
            ->get()->all();
    }

    /**
     * Income owed by nobody — a walk-in who bought food and never paid. It
     * belongs to no owner, so the debtors list cannot show it; without this it
     * would fall between the two reports and be owed by no one at all.
     *
     * @return object{owed: string, entries: int}
     */
    public function unassignedDebt(): object
    {
        return Tenant::table('ledger_entries')
            ->where('kind', 'income')->whereNull('owner_id')->whereRaw('amount > paid_amount')
            ->selectRaw('COALESCE(SUM('.self::OWED.'), 0) AS owed, COUNT(*) AS entries')
            ->first() ?? (object) ['owed' => '0', 'entries' => 0];
    }

    /**
     * What the charges of one visit or appointment come to: the gross and the
     * VAT inside it. The VAT of a line is worked out from the line's own rate
     * and **rounded there**, because a charge line is a figure an owner sees
     * printed — deliberately unlike BillingService, which adds in cents and
     * rounds once, having no per-line figure anyone reads.
     *
     * A line's discount comes off first and the line is rounded to cents
     * there, as printed; its VAT is the VAT inside what is left.
     *
     * The count is called charged, not lines: LINES is a reserved word in
     * MySQL and MariaDB (LOAD DATA … LINES TERMINATED BY), and an alias of
     * that name is a syntax error on both.
     *
     * @param  string  $column  'record_id' or 'appointment_id' (Registry fields of 'charges')
     * @return object{gross: string, vat: string, charged: int}
     */
    public function chargeTotals(string $column, string $id): object
    {
        $line = 'ROUND(price * quantity * (100 - discount) / 100, 2)';

        return Tenant::table('charges')->where($column, $id)
            ->selectRaw("COALESCE(SUM($line), 0) AS gross,"
                ." COALESCE(SUM(ROUND($line * vat_rate / (100 + vat_rate), 2)), 0) AS vat, COUNT(*) AS charged")
            ->first() ?? (object) ['gross' => '0', 'vat' => '0', 'charged' => 0];
    }

    /** The sum of one entry's payments (0 with none). */
    public function paidTotal(string $entryId): string
    {
        return (string) (Tenant::table('payments')->where('entry_id', $entryId)->sum('amount') ?: '0');
    }

    /**
     * The entry made for a batch, a visit or an appointment, if there is one.
     *
     * @param  string  $column  a Registry fk field of 'ledger_entries'
     */
    public function entryFor(string $column, string $id): ?object
    {
        return Tenant::table('ledger_entries')->where($column, $id)
            ->orderBy('entry_id')->select('entry_id', 'amount', 'paid_amount', 'status')->first();
    }
}
