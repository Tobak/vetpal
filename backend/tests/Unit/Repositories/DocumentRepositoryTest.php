<?php

namespace Tests\Unit\Repositories;

use App\Repositories\DocumentRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class DocumentRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_an_owners_animals_are_read_for_one_clinic_with_the_code_bound(): void
    {
        $q = $this->captureQueries(fn () => (new DocumentRepository)->petsOf("O001' or 1=1 --"));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `p`.`user_id` = ? and `p`.`owner_id` = ?', $sql);
        $this->assertStringContainsString('order by `p`.`name` asc', $sql);
        // Every join carries the user as well as the key, so a link can never be
        // followed into another clinic's records (App\Support\Tenant::on).
        foreach ([
            'left join `species` as `s` on `s`.`species_id` = `p`.`species_id` and `s`.`user_id` = `p`.`user_id`',
            'left join `breeds` as `b` on `b`.`breed_id` = `p`.`breed_id` and `b`.`user_id` = `p`.`user_id`',
        ] as $join) {
            $this->assertStringContainsString($join, $sql);
        }
        $this->assertSame([self::TENANT, "O001' or 1=1 --"], $this->bindingsOf($q));
    }

    public function test_the_animal_of_a_history_is_read_with_its_owner_and_never_through_an_inner_join(): void
    {
        $q = $this->captureQueries(fn () => (new DocumentRepository)->patient('P001'));

        $sql = $this->sqlOf($q);
        foreach ([
            'left join `owners` as `o` on `o`.`owner_id` = `p`.`owner_id` and `o`.`user_id` = `p`.`user_id`',
            'left join `species` as `s` on `s`.`species_id` = `p`.`species_id` and `s`.`user_id` = `p`.`user_id`',
            'left join `breeds` as `b` on `b`.`breed_id` = `p`.`breed_id` and `b`.`user_id` = `p`.`user_id`',
        ] as $join) {
            $this->assertStringContainsString($join, $sql);
        }
        // Left joins throughout: an animal whose owner's row is somehow gone
        // still has a history to print.
        $this->assertStringNotContainsString('inner join', $sql);
        $this->assertStringContainsString('where `p`.`user_id` = ? and `p`.`patient_id` = ?', $sql);
        $this->assertSame([self::TENANT, 'P001'], $this->bindingsOf($q));
    }

    public function test_every_part_of_a_history_is_read_newest_first_and_capped(): void
    {
        $repo = new DocumentRepository;

        $visits = $this->captureQueries(fn () => $repo->visits('P001', 401));
        $this->assertStringContainsString('where `h`.`user_id` = ? and `h`.`patient_id` = ?', $this->sqlOf($visits));
        $this->assertStringContainsString('order by `h`.`visit_date` desc, `h`.`record_id` desc limit 401', $this->sqlOf($visits));
        $this->assertSame([self::TENANT, 'P001'], $this->bindingsOf($visits));

        $stays = $this->captureQueries(fn () => $repo->stays('P001', 401));
        $this->assertStringContainsString('order by `y`.`admitted_at` desc, `y`.`stay_id` desc limit 401', $this->sqlOf($stays));
        $this->assertStringContainsString('left join `cages` as `c` on `c`.`cage_id` = `y`.`cage_id` and `c`.`user_id` = `y`.`user_id`',
            $this->sqlOf($stays));

        $medications = $this->captureQueries(fn () => $repo->medications('P001', 401));
        $this->assertStringContainsString('order by `t`.`start_date` desc, `t`.`medication_id` desc limit 401',
            $this->sqlOf($medications));

        $prescriptions = $this->captureQueries(fn () => $repo->prescriptions('P001', 401));
        $this->assertStringContainsString('order by `r`.`issued_on` desc, `r`.`prescription_id` desc limit 401',
            $this->sqlOf($prescriptions));
        $this->assertStringContainsString('left join `veterinarians` as `v` on `v`.`veterinarian_id` = `r`.`veterinarian_id` and `v`.`user_id` = `r`.`user_id`',
            $this->sqlOf($prescriptions));
    }

    public function test_the_medicines_are_read_in_one_query_and_no_prescriptions_asks_nothing(): void
    {
        $q = $this->captureQueries(fn () => (new DocumentRepository)->prescribedMedicines(['Q001', 'Q002']));

        $this->assertCount(1, $q);
        $this->assertStringContainsString('where `prescription_items`.`user_id` = ? and `prescription_id` in (?, ?)', $this->sqlOf($q));
        $this->assertStringContainsString('order by `prescription_id` asc, `item_id` asc', $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'Q001', 'Q002'], $this->bindingsOf($q));

        // An empty set of keys asks nothing at all, rather than a query whose
        // `in ()` would be a syntax error or, worse, match everything.
        $this->assertSame([], $this->captureQueries(fn () => (new DocumentRepository)->prescribedMedicines([])));
    }

    public function test_a_stay_is_read_for_one_clinic_with_the_names_it_kept(): void
    {
        $q = $this->captureQueries(fn () => (new DocumentRepository)->stay("Y001' or 1=1 --"));

        $sql = $this->sqlOf($q);
        foreach ([
            'left join `cages` as `c` on `c`.`cage_id` = `y`.`cage_id` and `c`.`user_id` = `y`.`user_id`',
            'left join `veterinarians` as `v` on `v`.`veterinarian_id` = `y`.`veterinarian_id` and `v`.`user_id` = `y`.`user_id`',
            'left join `clinical_history` as `h` on `h`.`record_id` = `y`.`record_id` and `h`.`user_id` = `y`.`user_id`',
        ] as $join) {
            $this->assertStringContainsString($join, $sql);
        }
        // Left joins throughout: a stay whose cage, vet or visit has been
        // deleted still prints, under the name the row kept of each.
        $this->assertStringNotContainsString('inner join', $sql);
        foreach ([
            'COALESCE(c.name, y.cage_name) as cage',
            'COALESCE(v.name, y.veterinarian_name) as vet',
            'COALESCE(h.visit_date, y.record_name) as visit',
        ] as $kept) {
            $this->assertStringContainsString($kept, $sql);
        }
        $this->assertStringContainsString('where `y`.`user_id` = ? and `y`.`stay_id` = ?', $sql);
        $this->assertSame([self::TENANT, "Y001' or 1=1 --"], $this->bindingsOf($q));
    }

    public function test_the_checks_of_a_stay_are_read_newest_first_and_capped(): void
    {
        $q = $this->captureQueries(fn () => (new DocumentRepository)->checks('Y001', 401));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `e`.`user_id` = ? and `e`.`stay_id` = ?', $sql);
        // Newest first, as every part of a history is: a cut then leaves off the
        // oldest check and never the last one taken.
        $this->assertStringContainsString('order by `e`.`checked_at` desc, `e`.`sheet_id` desc limit 401', $sql);
        $this->assertStringContainsString('left join `veterinarians` as `v` on `v`.`veterinarian_id` = `e`.`veterinarian_id` and `v`.`user_id` = `e`.`user_id`',
            $sql);
        // The four columns the stay's own card leaves off: a report is read whole.
        foreach (['`e`.`weight_kg`', '`e`.`urine`', '`e`.`faeces`', '`e`.`notes`'] as $column) {
            $this->assertStringContainsString($column, $sql);
        }
        $this->assertSame([self::TENANT, 'Y001'], $this->bindingsOf($q));
    }
}
