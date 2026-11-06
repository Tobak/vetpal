<?php

namespace App\Services;

use App\Repositories\AccountingRepository;
use App\Repositories\RecordRepository;
use App\Support\Registry;
use Illuminate\Support\Carbon;

/**
 * The books keep themselves: what a delivery cost becomes an expense, what a
 * visit or an appointment was charged becomes one income entry, and what has
 * been paid off an entry follows its payments. It is the table validator of
 * 'ledger_entries' as well, so a kind can't wear another kind's category.
 *
 * Shaped like App\Services\StockService, and for the same reason: a rollup the
 * app keeps (an entry's amount, paid_amount and status, as products.stock is
 * kept from batches and uses) is written in one place, by the listener that
 * sees every save and delete of the rows it is made of
 * (App\Listeners\AdjustLedger, on the Registry's 'ledger' flag).
 *
 * The stored row of what was saved comes in as $before, and it matters: a
 * charge or a payment moved to another record leaves one entry as well as
 * joining another, and only the row as it was says which one to go back to.
 *
 * Money is added in cents as integers and divided once, never summed as
 * floats — the same rule App\Services\BillingService works by.
 */
class LedgerService
{
    /** Most an amount can be: decimal(10,2) with the two decimals. */
    public const MAX_AMOUNT = 99999999.99;

    /** Which categories belong to which kind (the Registry holds them in one enum). */
    public const CATEGORIES = [
        'income' => ['services', 'products', 'income_other'],
        'expense' => ['materials', 'rent', 'salaries', 'utilities', 'equipment', 'tax', 'expense_other'],
    ];

    /** The field of 'charges' and of 'ledger_entries' naming each thing an entry can be about. */
    private const PARENTS = ['clinical_history' => 'record_id', 'appointments' => 'appointment_id'];

    public function __construct(private AccountingRepository $accounting, private RecordRepository $records) {}

    /**
     * An entry's category has to belong to its kind (the table validator of
     * 'ledger_entries'): the Registry offers all of them in one list, because
     * a field's options can't depend on another field's value.
     *
     * @return string[]
     */
    public function rowErrors(array $data): array
    {
        $kind = (string) ($data['kind'] ?? '');
        $category = (string) ($data['category'] ?? '');
        if ($kind === '' || $category === '' || in_array($category, self::CATEGORIES[$kind] ?? [], true)) {
            return [];
        }

        return [__('«:field» :value does not belong to :kind.', [
            'field' => Registry::fieldLabel('ledger_entries', 'category'),
            'value' => Registry::enumLabel(Registry::get('ledger_entries')['fields']['category'], $category),
            'kind' => mb_strtolower(Registry::enumLabel(Registry::get('ledger_entries')['fields']['kind'], $kind)),
        ])];
    }

    /**
     * A batch, a charge or a payment was saved: work the books out again.
     * $before is the stored row of an update ([] when it is new), so a row
     * that has moved leaves the entry it came from behind in the right state.
     */
    public function saved(string $table, string $id, array $before): void
    {
        $row = $this->records->find($table, $id);
        if ($row === null) {
            return;
        }
        if ($table === 'stock_batches') {
            $this->fromBatch($row);
        } elseif ($table === 'charges') {
            foreach ($this->parentsOf($row, $before) as [$parent, $parentId]) {
                $this->fromCharges($parent, $parentId);
            }
        } elseif ($table === 'payments') {
            foreach (array_unique([(string) $row['entry_id'], (string) ($before['entry_id'] ?? $row['entry_id'])]) as $entryId) {
                $this->recount($entryId);
            }
        }
    }

    /**
     * A charge or a payment was deleted ($row: the row as it was).
     *
     * A deleted **batch** is deliberately not handled: the expense happened,
     * and the database has already cleared the entry's batch_id (ON DELETE SET
     * NULL), so there would be nothing left to find anyway. The entry stays,
     * still reading «Product, lot L001», and the books do not change because a
     * delivery record was tidied up.
     */
    public function deleted(string $table, array $row): void
    {
        if ($table === 'charges') {
            foreach ($this->parentsOf($row, []) as [$parent, $parentId]) {
                $this->fromCharges($parent, $parentId);
            }
        } elseif ($table === 'payments') {
            $this->recount((string) $row['entry_id']);
        }
    }

    /* ----------------------------------------------------- the three rollups */

    /**
     * What a delivery cost: one expense entry per batch, owed until the
     * clinic records paying the supplier. Clearing the cost takes it away.
     */
    private function fromBatch(array $batch): void
    {
        $batchId = (string) $batch['batch_id'];
        // Nothing, or nothing it cost: a delivery that was free is not an expense,
        // and the field's hint tells the clinic that clearing the cost takes the
        // entry away — which a reader may well do by typing a 0.
        if ($batch['total_cost'] === null || self::cents((string) $batch['total_cost']) === 0) {
            $this->removeEntryFor('batch_id', $batchId);

            return;
        }
        $product = $this->records->find('products', (string) $batch['product_id']);
        $this->put('batch_id', $batchId, [
            'kind' => 'expense',
            'category' => 'materials',
            'entry_date' => $batch['received_date'] ?? Carbon::now()->format('Y-m-d'),
            'description' => self::aboutBatch((string) ($product['name'] ?? $batch['product_id']), (string) $batch['lot_number']),
            'amount' => self::money((string) $batch['total_cost']),
        ]);
    }

    /**
     * What a visit or an appointment was charged: one income entry for all of
     * its lines, owed by the animal's owner. The first charge makes it and the
     * last one taken off takes it away — unless something has been paid
     * against it, which would be throwing a receipt out.
     */
    private function fromCharges(string $parentTable, string $parentId): void
    {
        $column = self::PARENTS[$parentTable];
        $totals = $this->accounting->chargeTotals($column, $parentId);
        $parent = $this->records->find($parentTable, $parentId);
        if ((int) $totals->charged === 0 || $parent === null) {
            $this->removeEntryFor($column, $parentId, keepPaid: true);

            return;
        }
        $patient = $this->records->find('patients', (string) $parent['patient_id']);
        $date = $parentTable === 'clinical_history'
            ? (string) $parent['visit_date']
            : mb_substr((string) $parent['start_time'], 0, 10);
        $this->put($column, $parentId, [
            'kind' => 'income',
            'category' => 'services',
            'entry_date' => $date,
            'description' => self::aboutRecord($column, $date, (string) ($patient['name'] ?? '')),
            'amount' => self::money((string) $totals->gross),
            'vat_amount' => self::money((string) $totals->vat),
            'owner_id' => $patient['owner_id'] ?? null,
        ]);
    }

    /** What has been paid off an entry, and so whether it is still owed. */
    private function recount(string $entryId): void
    {
        $entry = $this->records->find('ledger_entries', $entryId);
        if ($entry === null) {
            return; // the entry went with its payments (ON DELETE CASCADE)
        }
        $paid = self::cents($this->accounting->paidTotal($entryId));
        $this->records->update('ledger_entries', $entryId, [
            'paid_amount' => self::fromCents($paid),
            'status' => self::status($paid, self::cents((string) $entry['amount'])),
        ]);
    }

    /* ------------------------------------------- what an entry is called */

    /**
     * What the books' own entries are called, for the reader in front of them:
     * «Επίσκεψη 2026-11-03 — Λούνα», «Appointment 2026-11-02 — Τσάρλι»,
     * «Ketamina 100 mg/ml, lotto KT9043». [entryId => the sentence], asked on
     * every read of the table (the Registry's 'describer', see
     * App\Services\RecordService): the description is a stored column — it has
     * to be, being what a list searches and sorts by and what an entry whose
     * visit or delivery has since been tidied up is left saying — so one
     * language's words go into it and every other language is said here.
     *
     * An entry still holding its link is named **afresh**, never read off the
     * column: between the two, the words in the column may be a description of
     * an earlier state of the thing (an appointment that has been re-timed
     * since, or a bill whose last charge came off it and whose entry was kept
     * because something had been paid), while the link is what it is about
     * now. So the column answers for one case only, and it is the case the
     * link cannot: a record tidied away, every link here being SET NULL.
     *
     * @param  string[]|null  $ids  those entries, or null for all of them
     * @return array<string, string>
     */
    public function descriptions(?array $ids = null): array
    {
        $out = [];
        foreach ($this->accounting->entryParts($ids) as $p) {
            $said = self::say($p);
            if ($said !== null) {
                $out[(string) $p->entry_id] = $said;
            }
        }

        return $out;
    }

    /**
     * One entry of App\Repositories\AccountingRepository::entryParts, said in
     * the language of whoever is asking (the two namers below go through
     * __(), as the writing of it does), or null where what it was about is no
     * longer there to name it.
     */
    private static function say(object $p): ?string
    {
        if ($p->batch_id !== null && $p->lot_number !== null) {
            return self::aboutBatch((string) ($p->product ?? $p->batch_id), (string) $p->lot_number);
        }
        if ($p->record_id !== null && $p->visit_date !== null) {
            return self::aboutRecord('record_id', (string) $p->visit_date, (string) $p->visit_patient);
        }
        if ($p->appointment_id !== null && $p->start_time !== null) {
            return self::aboutRecord('appointment_id', mb_substr((string) $p->start_time, 0, 10),
                (string) $p->appointment_patient);
        }

        return null;
    }

    /**
     * What money run up on a visit or an appointment is called: «Επίσκεψη
     * 2026-11-03 — Λούνα». The word is the **entry's own** for that link —
     * the one its card and the lists' columns are headed with — and not the
     * table's name, which would have a visit's takings reading «Ιατρικό
     * ιστορικό 2026-11-03 — Λούνα».
     */
    private static function aboutRecord(string $column, string $date, string $patient): string
    {
        return __(':kind :date — :patient', [
            'kind' => Registry::fieldLabel('ledger_entries', $column),
            'date' => $date, 'patient' => $patient,
        ]);
    }

    /** What a delivery cost is called: «Κεταμίνη 100 mg/ml, παρτίδα KT9043». */
    private static function aboutBatch(string $product, string $lot): string
    {
        return __(':product, lot :lot', ['product' => $product, 'lot' => $lot]);
    }

    /* ------------------------------------------------------------- the entry */

    /**
     * The one entry about $column = $id, written or made. Its own status
     * follows what has been paid against it, since changing the amount can
     * settle it or unsettle it.
     */
    private function put(string $column, string $id, array $values): void
    {
        $entry = $this->accounting->entryFor($column, $id);
        $paid = $entry === null ? 0 : self::cents((string) $entry->paid_amount);
        $values['status'] = self::status($paid, self::cents((string) $values['amount']));
        if ($entry === null) {
            $this->records->insertWithNewId('ledger_entries', $values + [$column => $id, 'paid_amount' => '0.00']);

            return;
        }
        $this->records->update('ledger_entries', (string) $entry->entry_id, $values);
    }

    /**
     * Take the entry about $column = $id away.
     *
     * With $keepPaid, one that has been paid against is **kept and brought down
     * to what was actually paid** instead: money that came in is not unsaid by
     * deleting the line it was for, but neither is a bill that no longer exists
     * left standing at its old amount — that would go on reporting income
     * nobody is charged for and an owner owing the difference with nothing
     * behind it. Charged 100, took 20, every line gone: the books say 20, taken.
     */
    private function removeEntryFor(string $column, string $id, bool $keepPaid = false): void
    {
        $entry = $this->accounting->entryFor($column, $id);
        if ($entry === null) {
            return;
        }
        $paid = self::cents((string) $entry->paid_amount);
        if ($keepPaid && $paid > 0) {
            $this->records->update('ledger_entries', (string) $entry->entry_id, [
                'amount' => self::fromCents($paid),
                'vat_amount' => '0.00', // there are no lines left to work a rate out from
                'status' => 'paid',
            ]);

            return;
        }
        $this->records->delete('ledger_entries', (string) $entry->entry_id);
    }

    /* ------------------------------------------------------------- the small */

    /**
     * The visit or appointment a charge is on, and the one it was on before —
     * both, when it has been moved, so neither is left wrong.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function parentsOf(array $row, array $before): array
    {
        $parents = [];
        foreach (self::PARENTS as $table => $column) {
            foreach ([$row[$column] ?? null, $before[$column] ?? null] as $id) {
                if ($id !== null && ! isset($parents[$table.$id])) {
                    $parents[$table.$id] = [$table, (string) $id];
                }
            }
        }

        return array_values($parents);
    }

    /** Owed, part-paid or settled. */
    private static function status(int $paidCents, int $amountCents): string
    {
        if ($paidCents <= 0) {
            return 'unpaid';
        }

        return $paidCents >= $amountCents ? 'paid' : 'partly';
    }

    /** A decimal column's value as whole cents (rounded, never truncated). */
    private static function cents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /** Whole cents back to what a decimal(10,2) column holds. */
    private static function fromCents(int $cents): string
    {
        return self::money((string) ($cents / 100));
    }

    /**
     * A database sum back to the two decimals a column holds, capped at what
     * the column can hold so an absurd total is refused by the app rather than
     * by MySQL (error 1264 would lose the save with no readable message).
     */
    private static function money(string $amount): string
    {
        return number_format(min((float) $amount, self::MAX_AMOUNT), 2, '.', '');
    }
}
