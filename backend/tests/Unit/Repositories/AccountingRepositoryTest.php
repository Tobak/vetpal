<?php

namespace Tests\Unit\Repositories;

use App\Repositories\AccountingRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class AccountingRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_every_report_query_is_one_clinics_and_binds_its_dates(): void
    {
        $queries = $this->captureQueries(function () {
            $repo = new AccountingRepository;
            $repo->totals('2026-01-01', '2026-12-31');
            $repo->byCategory('2026-01-01', '2026-12-31');
            $repo->byMonth('2026-01-01', '2026-12-31');
            $repo->entries('2026-01-01', '2026-12-31', 1000);
            $repo->countEntries('2026-01-01', '2026-12-31');
        });
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('where `ledger_entries`.`user_id` = ? and `entry_date` between ? and ?', $sql);
        $this->assertStringContainsString('group by `kind`', $sql);
        $this->assertStringContainsString("DATE_FORMAT(entry_date, '%Y-%m')", $sql);
        // The owner's name is joined on the code AND the clinic, as every link is.
        $this->assertStringContainsString('left join `owners` as `o` on `o`.`owner_id` = `e`.`owner_id` and `o`.`user_id` = `e`.`user_id`', $sql);
        $this->assertStringContainsString('limit 1000', $sql);

        $t = self::TENANT;
        $this->assertSame([
            $t, '2026-01-01', '2026-12-31',   // totals
            $t, '2026-01-01', '2026-12-31',   // byCategory
            $t, '2026-01-01', '2026-12-31',   // byMonth
            $t, '2026-01-01', '2026-12-31',   // entries
            $t, '2026-01-01', '2026-12-31',   // countEntries
        ], $this->bindingsOf($queries));
    }

    /**
     * What names an entry is read for one clinic, through its own links, and
     * only for the entries that have one: the words stored on an entry whose
     * record has been tidied away are all it has and nothing is asked for it.
     */
    public function test_what_names_an_entry_is_read_for_this_clinic_alone(): void
    {
        $queries = $this->captureQueries(function () {
            $repo = new AccountingRepository;
            $repo->entryParts(['E001', 'E002']);
            $repo->entryParts();              // the lot, for a dropdown
            $this->assertSame([], $repo->entryParts([]));   // asked about nothing: no query
        });
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('left join `clinical_history` as `h` on `h`.`record_id` = `e`.`record_id` and `h`.`user_id` = `e`.`user_id`', $sql);
        $this->assertStringContainsString('left join `patients` as `hp` on `hp`.`patient_id` = `h`.`patient_id` and `hp`.`user_id` = `h`.`user_id`', $sql);
        $this->assertStringContainsString('left join `products` as `p` on `p`.`product_id` = `b`.`product_id` and `p`.`user_id` = `b`.`user_id`', $sql);
        $this->assertStringContainsString('`e`.`record_id` is not null or `e`.`appointment_id` is not null or `e`.`batch_id` is not null', $sql);
        // Nothing of the description is read: the words are not what it is said by.
        $this->assertStringNotContainsString('`e`.`description`', $sql);

        $t = self::TENANT;
        $this->assertSame([$t, 'E001', 'E002', $t], $this->bindingsOf($queries));
    }

    public function test_what_is_owed_is_the_arithmetic_and_never_the_status_column(): void
    {
        $queries = $this->captureQueries(function () {
            $repo = new AccountingRepository;
            $repo->outstanding();
            $repo->unassignedDebt();
            $repo->debtors('2026-10-01', '2026-09-01', '2026-08-02');
        });
        $sql = $this->sqlOf($queries);

        // A deposit can never eat into another bill's debt.
        $this->assertStringContainsString('GREATEST(amount - paid_amount, 0)', $sql);
        $this->assertStringContainsString('amount > paid_amount', $sql);
        // The status column is read by no report, so correcting it by hand is harmless.
        $this->assertStringNotContainsString('`status`', $sql);
        $this->assertStringContainsString('inner join `owners` as `o` on `o`.`owner_id` = `e`.`owner_id` and `o`.`user_id` = `e`.`user_id`', $sql);

        $t = self::TENANT;
        $this->assertSame([
            $t,                     // outstanding
            $t, 'income',           // unassignedDebt
            // debtors: a selectRaw's bindings compile before the where's, so the three
            // ageing boundaries come first — each CASE naming the ones it compares —
            // and the clinic and the kind follow.
            '2026-10-01', '2026-10-01', '2026-09-01', '2026-09-01', '2026-08-02', '2026-08-02', $t, 'income',
        ], $this->bindingsOf($queries));
    }

    public function test_the_takings_leave_a_written_off_balance_out(): void
    {
        $queries = $this->captureQueries(fn () => (new AccountingRepository)->paymentsByMethod('2026-10-01', '2026-10-31'));
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('inner join `ledger_entries` as `e` on `e`.`entry_id` = `p`.`entry_id` and `e`.`user_id` = `p`.`user_id`', $sql);
        $this->assertStringContainsString('`p`.`method` != ?', $sql);
        $this->assertSame([self::TENANT, '2026-10-01', '2026-10-31', 'write_off'], $this->bindingsOf($queries));
    }

    public function test_the_rollup_reads_bind_their_codes(): void
    {
        $queries = $this->captureQueries(function () {
            $repo = new AccountingRepository;
            $repo->chargeTotals('record_id', "H001'--");
            $repo->paidTotal('E001');
            $repo->entryFor('batch_id', 'L001');
        });
        $sql = $this->sqlOf($queries);

        // LINES is reserved in MySQL and MariaDB: the count must not be called that.
        $this->assertStringContainsString('COUNT(*) AS charged', $sql);
        $this->assertStringNotContainsString('AS lines', $sql);
        // The discount comes off the line first, and the VAT is the VAT inside what is left.
        $line = 'ROUND(price * quantity * (100 - discount) / 100, 2)';
        $this->assertStringContainsString("COALESCE(SUM($line), 0) AS gross", $sql);
        $this->assertStringContainsString("ROUND($line * vat_rate / (100 + vat_rate), 2)", $sql);
        $this->assertSame([self::TENANT, "H001'--", self::TENANT, 'E001', self::TENANT, 'L001'],
            $this->bindingsOf($queries));
    }
}
