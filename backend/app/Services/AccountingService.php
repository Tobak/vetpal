<?php

namespace App\Services;

use App\Repositories\AccountingRepository;
use App\Support\Registry;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

/**
 * What the books add up to: the summary over a period and the debtors list.
 *
 * The date handling is App\Services\StockService::register's, down to the
 * strict parse and the swap, because the page that reads this one
 * (frontend/src/app/pages/accounting-page.ts) is the register page's twin and
 * binds its two date pickers to the range this hands back. The default is
 * **this calendar year**, 1 January to 31 December, not a month — the summary
 * is broken down by month, and a month's worth of that is one bar — and not
 * the last twelve months either: a clinic's books, its accountant and its tax
 * return all count the year from January.
 *
 * Every figure leaves here as a number of euros rounded to the cent, like
 * App\Services\BillingService's *_eur keys, so the browser can hand it
 * straight to money() (frontend/src/app/shared/money.ts). Nothing here is
 * read from an entry's status column: see AccountingRepository.
 *
 * Amounts in the books are **gross** (the VAT is inside them), so every total
 * here comes in three parts — the gross, the VAT in it and the net left over,
 * which is the income or the cost itself. The VAT of a charged visit is worked
 * out from the services' own rates (App\Services\LedgerService); on an expense
 * it is only ever what the clinic entered on the record, a delivery's invoice
 * naming no rate, so an expense's net is its gross until someone fills it in.
 */
class AccountingService
{
    /** Most entries listed in one report; the count says how many there really are. */
    public const MAX_ENTRIES = 1000;

    /**
     * Longest range a report covers, in months. Any Y-m-d is a date, so
     * ?from=0001-01-01&to=9999-12-31 would otherwise ask for ninety-six
     * thousand months — every one of them a row in the JSON and a bar in the
     * chart. Ten years is more than a clinic's books have ever held.
     */
    public const MAX_MONTHS = 120;

    /** The days a debt is grouped by on the debtors report. */
    public const AGEING = [30, 60, 90];

    public function __construct(private AccountingRepository $accounting, private LedgerService $ledger) {}

    /**
     * Income and expenses between two dates (Y-m-d, inclusive; this calendar
     * year by default).
     *
     * @return array<string, mixed>
     */
    public function report(string $from = '', string $to = ''): array
    {
        [$f, $t] = $this->range($from, $to);
        $totals = $this->byKind($this->accounting->totals($f, $t), [
            'gross' => 'gross_eur', 'vat' => 'vat_eur', 'paid' => 'paid_eur', 'owed' => 'owed_eur',
        ], ['entries' => 'entries']);
        $income = $totals['income']['gross_eur'];
        $expense = $totals['expense']['gross_eur'];
        // Every amount in the books is gross, with vat_amount the part of it that
        // is the state's — so the net is the difference, and it is the figure an
        // accountant works from. Both are reported: the clinic's own takings are
        // gross, its income is net.
        $incomeNet = round($income - $totals['income']['vat_eur'], 2);
        $expenseNet = round($expense - $totals['expense']['vat_eur'], 2);

        // The entries are named for this reader, not in the language they were
        // written in (App\Services\LedgerService::descriptions): the report is
        // printed, and «Clinical History» in the middle of a Greek page is not
        // the clinic's own books.
        $entries = $this->accounting->entries($f, $t, self::MAX_ENTRIES);
        $said = $this->ledger->descriptions(array_map(fn (object $r) => (string) $r->entry_id, $entries));

        return [
            'from' => $f,
            'to' => $t,
            'income_eur' => $income,
            'expense_eur' => $expense,
            // 'result', not 'net': in one payload with net-of-VAT figures, a key
            // called net can only mean one of the two things.
            'result_eur' => round($income - $expense, 2),
            'income_net_eur' => $incomeNet,
            'expense_net_eur' => $expenseNet,
            'result_net_eur' => round($incomeNet - $expenseNet, 2),
            // What the clinic owes the state of it: the VAT it charged less the
            // VAT it was charged. Below zero is VAT to claim back, not a profit.
            'vat_due_eur' => round($totals['income']['vat_eur'] - $totals['expense']['vat_eur'], 2),
            'totals' => $totals,
            'months' => $this->months($f, $t),
            'categories' => array_map(fn (object $r) => [
                'kind' => (string) $r->kind,
                'category' => (string) $r->category,
                'gross_eur' => self::eur((string) $r->gross),
                'vat_eur' => self::eur((string) $r->vat),
                'net_eur' => round(self::eur((string) $r->gross) - self::eur((string) $r->vat), 2),
                'entries' => (int) $r->entries,
            ], $this->accounting->byCategory($f, $t)),
            'taken' => array_map(fn (object $r) => [
                'kind' => (string) $r->kind,
                'method' => (string) $r->method,
                'taken_eur' => self::eur((string) $r->taken),
                'payments' => (int) $r->payments,
            ], $this->accounting->paymentsByMethod($f, $t)),
            'outstanding' => $this->byKind($this->accounting->outstanding(), ['owed' => 'owed_eur'], ['entries' => 'entries']),
            'entries' => array_map(fn (object $r) => [
                'entry_id' => (string) $r->entry_id,
                'kind' => (string) $r->kind,
                'entry_date' => (string) $r->entry_date,
                'category' => (string) $r->category,
                'description' => (string) ($said[(string) $r->entry_id] ?? $r->description),
                'amount_eur' => self::eur((string) $r->amount),
                'vat_eur' => self::eur((string) ($r->vat_amount ?? '0')),
                'paid_eur' => self::eur((string) $r->paid_amount),
                'owed_eur' => round(max(self::eur((string) $r->amount) - self::eur((string) $r->paid_amount), 0), 2),
                'status' => (string) $r->status,
                'owner_id' => $r->owner_id === null ? null : (string) $r->owner_id,
                'owner' => $r->owner === null ? null : (string) $r->owner,
                'record_id' => $r->record_id === null ? null : (string) $r->record_id,
                'appointment_id' => $r->appointment_id === null ? null : (string) $r->appointment_id,
                'batch_id' => $r->batch_id === null ? null : (string) $r->batch_id,
            ], $entries),
            'entries_total' => $this->accounting->countEntries($f, $t),
        ];
    }

    /**
     * Who owes the clinic money, the oldest debt first, aged as of **today** —
     * not as of a range, because a debt is owed now or it is not.
     *
     * @return array<string, mixed>
     */
    public function debtors(): array
    {
        $today = Carbon::now()->startOfDay();
        [$thirty, $sixty, $ninety] = array_map(
            fn (int $days) => $today->copy()->subDays($days)->format('Y-m-d'), self::AGEING);
        $unassigned = $this->accounting->unassignedDebt();

        return [
            'as_of' => $today->format('Y-m-d'),
            'ageing' => self::AGEING,
            'debtors' => array_map(fn (object $r) => [
                'owner_id' => (string) $r->owner_id,
                'name' => (string) $r->name,
                'phone' => $r->phone === null ? null : (string) $r->phone,
                'email' => $r->email === null ? null : (string) $r->email,
                'owed_eur' => self::eur((string) $r->owed),
                'oldest' => (string) $r->oldest,
                'entries' => (int) $r->entries,
                'owed_30_eur' => self::eur((string) $r->owed_30),
                'owed_60_eur' => self::eur((string) $r->owed_60),
                'owed_90_eur' => self::eur((string) $r->owed_90),
                'owed_older_eur' => self::eur((string) $r->owed_older),
            ], $this->accounting->debtors($thirty, $sixty, $ninety)),
            // Income nobody is down as owing: it is in no debtor's row, so without
            // this the two reports would not add up to the same money.
            'unassigned_eur' => self::eur((string) $unassigned->owed),
            'unassigned_entries' => (int) $unassigned->entries,
        ];
    }

    /**
     * The two money figures of the dashboard's day: what the clinic took that
     * day, and what it is still owed.
     *
     * Taken is income paid **on** the day, a write-off left out by the
     * repository — it settles an entry without a cent changing hands, and the
     * figure answers «what came in today». Owed carries no date at all: a debt
     * is owed now or it is not, which is the rule the debtors report is read
     * by (AccountingService::debtors) and the reason the two live in one
     * answer rather than one range.
     *
     * @param  string  $day  Y-m-d
     * @return array{collected_eur: float, owed_eur: float, owed_entries: int}
     */
    public function dayMoney(string $day): array
    {
        $collected = 0.0;
        foreach ($this->accounting->paymentsByMethod($day, $day) as $row) {
            if ((string) $row->kind === 'income') {
                $collected += self::eur((string) $row->taken);
            }
        }
        $owed = ['owed_eur' => 0.0, 'owed_entries' => 0];
        foreach ($this->accounting->outstanding() as $row) {
            if ((string) $row->kind === 'income') {
                $owed = ['owed_eur' => self::eur((string) $row->owed), 'owed_entries' => (int) $row->entries];
            }
        }

        return ['collected_eur' => round($collected, 2), ...$owed];
    }

    /**
     * The month a day falls in, from its 1st to its last day: what came in,
     * what went out and the difference — the report's own three headline
     * figures (gross, by entry date) over that one month, for the dashboard's
     * tile into the report. One grouped query, not the report itself.
     *
     * @param  string  $day  Y-m-d
     * @return array{from: string, to: string, income_eur: float, expense_eur: float, result_eur: float}
     */
    public function month(string $day): array
    {
        $first = Carbon::parse($day)->startOfMonth();
        [$from, $to] = [$first->format('Y-m-d'), $first->copy()->endOfMonth()->format('Y-m-d')];
        $totals = $this->byKind($this->accounting->totals($from, $to), ['gross' => 'gross_eur'], []);
        $income = $totals['income']['gross_eur'];
        $expense = $totals['expense']['gross_eur'];

        return ['from' => $from, 'to' => $to, 'income_eur' => $income, 'expense_eur' => $expense,
            'result_eur' => round($income - $expense, 2)];
    }

    /* ------------------------------------------------------------- the small */

    /**
     * The gross per month and the VAT inside it, both kinds, with the **empty
     * months filled in** so the chart has no gaps and the bars are evenly
     * spaced. The VAT is per month as well, because a month is the period a
     * VAT return is made for.
     *
     * @return array<int, array{month: string, income_eur: float, income_vat_eur: float,
     *                          expense_eur: float, expense_vat_eur: float}>
     */
    private function months(string $from, string $to): array
    {
        $found = [];
        foreach ($this->accounting->byMonth($from, $to) as $row) {
            $found[(string) $row->month][(string) $row->kind] = $row;
        }
        $months = [];
        $month = Carbon::parse($from)->startOfMonth();
        $last = Carbon::parse($to)->startOfMonth();
        while ($month->lessThanOrEqualTo($last)) {
            $rows = $found[$month->format('Y-m')] ?? [];
            $months[] = [
                'month' => $month->format('Y-m'),
                'income_eur' => self::of($rows, 'income', 'gross'),
                'income_vat_eur' => self::of($rows, 'income', 'vat'),
                'expense_eur' => self::of($rows, 'expense', 'gross'),
                'expense_vat_eur' => self::of($rows, 'expense', 'vat'),
            ];
            $month = $month->addMonth();
        }

        return $months;
    }

    /**
     * One sum of one kind in a month — 0 where that kind had nothing in it,
     * which is most months of either.
     *
     * @param  array<string, object>  $rows  the kinds found in that month
     */
    private static function of(array $rows, string $kind, string $column): float
    {
        return isset($rows[$kind]) ? self::eur((string) $rows[$kind]->{$column}) : 0.0;
    }

    /**
     * Rows grouped by kind, every kind present even with nothing in it, so the
     * browser never has to ask whether a key is there.
     *
     * @param  array<int, object>  $rows
     * @param  array<string, string>  $money  database column => the *_eur key it becomes
     * @param  array<string, string>  $counts  database column => the key it becomes
     * @return array<string, array<string, float|int>>
     */
    private function byKind(array $rows, array $money, array $counts): array
    {
        $out = [];
        foreach (array_keys(Registry::get('ledger_entries')['fields']['kind']['options']) as $kind) {
            $out[$kind] = array_fill_keys(array_values($money), 0.0) + array_fill_keys(array_values($counts), 0);
        }
        foreach ($rows as $row) {
            $kind = (string) $row->kind;
            foreach ($money as $column => $key) {
                $out[$kind][$key] = self::eur((string) $row->{$column});
            }
            foreach ($counts as $column => $key) {
                $out[$kind][$key] = (int) $row->{$column};
            }
        }

        return $out;
    }

    /**
     * The range asked for, or this calendar year: a missing start is 1 January,
     * a missing end 31 December. Reversed dates are
     * swapped rather than refused, and anything that is not a real Y-m-d date
     * is ignored — '2026-02-30' among them (the strict '!Y-m-d' parse).
     *
     * @return array{0: string, 1: string}
     */
    private function range(string $from, string $to): array
    {
        $start = self::date($from);
        $end = self::date($to);
        if ($start === null || $end === null) {
            $year = Carbon::now()->startOfYear();
            $start ??= $year->toDateTimeImmutable();
            $end ??= $year->copy()->endOfYear()->startOfDay()->toDateTimeImmutable();
        }
        if ($end < $start) {
            [$start, $end] = [$end, $start];
        }
        // A range longer than MAX_MONTHS is pulled back to its end, not refused:
        // the page echoes the dates into its two pickers, so it has to hand back
        // a range it means.
        $earliest = Carbon::parse($end->format('Y-m-d'))->startOfMonth()->subMonths(self::MAX_MONTHS - 1);
        if ($earliest->greaterThan(Carbon::parse($start->format('Y-m-d')))) {
            $start = $earliest->toDateTimeImmutable();
        }

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    /** Strictly Y-m-d, or null: '2026-02-30' is not a date. */
    private static function date(string $value): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d && $d->format('Y-m-d') === $value ? $d : null;
    }

    /** A decimal column or a database sum as euros to the cent. */
    private static function eur(string $amount): float
    {
        return round((float) $amount, 2);
    }
}
