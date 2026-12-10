<?php

namespace Tests\Unit\Repositories;

use App\Repositories\HospitalizationRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/** The ward's queries, as prepared: one clinic, and every value a binding. */
class HospitalizationRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_the_board_joins_what_it_names_and_keeps_to_one_clinic(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->current(20));

        $sql = $this->sqlOf($q);
        // Every join carries the user as well as the key, the sub-select included,
        // so a link can never be followed into another clinic (Tenant::on).
        foreach ([
            'left join `patients` as `p` on `p`.`patient_id` = `s`.`patient_id` and `p`.`user_id` = `s`.`user_id`',
            'left join `owners` as `o` on `o`.`owner_id` = `p`.`owner_id` and `o`.`user_id` = `p`.`user_id`',
            'left join `cages` as `c` on `c`.`cage_id` = `s`.`cage_id` and `c`.`user_id` = `s`.`user_id`',
            'left join `veterinarians` as `v` on `v`.`veterinarian_id` = `s`.`veterinarian_id` and `v`.`user_id` = `s`.`user_id`',
            'on `e`.`stay_id` = `s`.`stay_id` and `e`.`user_id` = `s`.`user_id`',
        ] as $join) {
            $this->assertStringContainsString($join, $sql);
        }
        // Left joins throughout: an animal in a cage does not leave the board
        // because its own record was tidied up (the name it kept is read instead).
        $this->assertStringNotContainsString('inner join', $sql);
        $this->assertStringContainsString('COALESCE(p.name, s.patient_name) as patient', $sql);
        $this->assertStringContainsString('COALESCE(c.name, s.cage_name) as cage', $sql);
        $this->assertStringContainsString('COALESCE(v.name, s.veterinarian_name) as vet', $sql);
        // The longest stay first, and the code behind it so the order never
        // depends on the rows happening to come back in one.
        $this->assertStringContainsString('order by `s`.`admitted_at` asc, `s`.`stay_id` asc', $sql);
        $this->assertStringContainsString('limit 20', $sql);
        // The clinic twice (the sub-select has its own), the open status twice.
        $this->assertSame([self::TENANT, self::TENANT, HospitalizationRepository::OPEN], $this->bindingsOf($q));
    }

    /** One grouped read, not one per stay: the ward is one block of the dashboard. */
    public function test_the_last_check_is_one_grouped_sub_select(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->current(20));

        $this->assertCount(1, $q);
        $this->assertStringContainsString('MAX(checked_at) as last_checked_at', $this->sqlOf($q));
        $this->assertStringContainsString('group by `user_id`, `stay_id`', $this->sqlOf($q));
    }

    public function test_how_many_are_in_is_one_counted_status(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->openCount());

        $this->assertStringContainsString('select count(*) as `aggregate` from `hospitalizations` where `hospitalizations`.`user_id` = ? and `status` = ?',
            $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'in'], $this->bindingsOf($q));
    }

    public function test_how_many_are_overdue_is_a_bound_day(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->overdueCount('2026-11-21'));

        $this->assertStringContainsString('where `hospitalizations`.`user_id` = ? and `status` = ? and `expected_discharge` < ?',
            $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'in', '2026-11-21'], $this->bindingsOf($q));
    }

    public function test_a_days_figure_counts_open_stays_admitted_by_then(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->countInOn('2026-11-18 00:00:00', null));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('select count(*) as `aggregate` from `hospitalizations`', $sql);
        $this->assertStringContainsString('where `hospitalizations`.`user_id` = ? and `status` = ? and `admitted_at` < ?', $sql);
        $this->assertStringNotContainsString('expected_discharge', $sql);
        $this->assertSame([self::TENANT, 'in', '2026-11-18 00:00:00'], $this->bindingsOf($q));

        // A day still to come: only the ones expected out that day or later.
        $future = $this->captureQueries(fn () => (new HospitalizationRepository)->countInOn('2026-12-25 00:00:00', '2026-12-24'));
        $this->assertStringContainsString('and `admitted_at` < ? and `expected_discharge` >= ?', $this->sqlOf($future));
        $this->assertSame([self::TENANT, 'in', '2026-12-25 00:00:00', '2026-12-24'], $this->bindingsOf($future));
    }

    public function test_another_stay_of_the_same_animal_is_asked_for_by_bound_code(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->openFor("P001' or 1=1 --", 'Y002'));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `hospitalizations`.`user_id` = ? and `patient_id` = ? and `status` = ? and `stay_id` != ?', $sql);
        $this->assertSame([self::TENANT, "P001' or 1=1 --", 'in', 'Y002'], $this->bindingsOf($q));
    }

    public function test_what_else_is_in_the_cage_leaves_this_stay_out(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)->openInCage('D003', 'Y007'));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `s`.`user_id` = ? and `s`.`cage_id` = ? and `s`.`status` = ? and `s`.`stay_id` != ?', $sql);
        $this->assertStringContainsString('COALESCE(p.name, s.patient_name) as patient', $sql);
        $this->assertSame([self::TENANT, 'D003', 'in', 'Y007'], $this->bindingsOf($q));
    }

    /**
     * Who is in a page of cages: one read for all of them, every code a
     * binding, and the pet read through the name the stay kept of it.
     */
    public function test_who_is_in_a_page_of_cages_is_one_read_with_every_code_bound(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)
            ->openInCages(['D001', "D002' or 1=1 --", 'D003']));

        $this->assertCount(1, $q);
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `s`.`user_id` = ? and `s`.`cage_id` in (?, ?, ?) and `s`.`status` = ?', $sql);
        $this->assertStringContainsString('left join `patients` as `p` on `p`.`patient_id` = `s`.`patient_id` and `p`.`user_id` = `s`.`user_id`', $sql);
        $this->assertStringContainsString('COALESCE(p.name, s.patient_name) as patient', $sql);
        $this->assertStringContainsString('order by `s`.`admitted_at` asc, `s`.`stay_id` asc', $sql);
        $this->assertSame([self::TENANT, 'D001', "D002' or 1=1 --", 'D003', 'in'], $this->bindingsOf($q));
    }

    /**
     * The week's ward: a stay belongs to it when it began before the week
     * ended **and** had not ended before the week began — the open ones
     * passing the second half by being open at all. Both moments are bindings,
     * and the clinic is still the first of them.
     */
    public function test_the_ward_week_asks_for_every_stay_that_overlaps_it(): void
    {
        $q = $this->captureQueries(fn () => (new HospitalizationRepository)
            ->overlapping('2026-10-19 00:00:00', '2026-10-26 00:00:00', 100));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `s`.`user_id` = ? and `s`.`admitted_at` < ? and (`s`.`discharged_at` is null or `s`.`discharged_at` >= ?)', $sql);
        // Read as the board is: the names through what the stay kept of each,
        // every join carrying the user, the longest stay first.
        $this->assertStringNotContainsString('inner join', $sql);
        $this->assertStringContainsString('COALESCE(p.name, s.patient_name) as patient', $sql);
        $this->assertStringContainsString('order by `s`.`admitted_at` asc, `s`.`stay_id` asc', $sql);
        $this->assertStringContainsString('limit 100', $sql);
        $this->assertSame([self::TENANT, '2026-10-26 00:00:00', '2026-10-19 00:00:00'], $this->bindingsOf($q));
    }
}
