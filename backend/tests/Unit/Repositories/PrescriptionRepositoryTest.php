<?php

namespace Tests\Unit\Repositories;

use App\Repositories\PrescriptionRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class PrescriptionRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_the_medicines_of_a_prescription_are_read_in_the_order_they_were_written(): void
    {
        $q = $this->captureQueries(fn () => (new PrescriptionRepository)->items("Q001'--"));

        $this->assertStringContainsString('from `prescription_items` where `prescription_items`.`user_id` = ? and `prescription_id` = ? order by `item_id` asc',
            $this->sqlOf($q));
        $this->assertSame([self::TENANT, "Q001'--"], $this->bindingsOf($q));
    }

    public function test_asking_whether_one_is_an_antimicrobial_narrows_the_clinic_and_binds_the_code(): void
    {
        $q = $this->captureQueries(fn () => (new PrescriptionRepository)->hasAntimicrobial('Q001'));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('select exists', $sql);
        $this->assertStringContainsString('`prescription_items`.`user_id` = ? and `prescription_id` = ? and `antimicrobial` = ?', $sql);
        $this->assertSame([self::TENANT, 'Q001', 'yes'], $this->bindingsOf($q));
    }

    public function test_the_document_joins_the_records_the_sheet_names_and_keeps_to_one_clinic(): void
    {
        $q = $this->captureQueries(fn () => (new PrescriptionRepository)->document('Q001'));

        $sql = $this->sqlOf($q);
        // Every join carries the user as well as the key, so a link can never be
        // followed into another clinic's records (App\Support\Tenant::on).
        foreach ([
            'left join `patients` as `p` on `p`.`patient_id` = `r`.`patient_id` and `p`.`user_id` = `r`.`user_id`',
            'left join `owners` as `o` on `o`.`owner_id` = `p`.`owner_id` and `o`.`user_id` = `p`.`user_id`',
            'left join `species` as `s` on `s`.`species_id` = `p`.`species_id` and `s`.`user_id` = `p`.`user_id`',
            'left join `breeds` as `b` on `b`.`breed_id` = `p`.`breed_id` and `b`.`user_id` = `p`.`user_id`',
            'left join `veterinarians` as `v` on `v`.`veterinarian_id` = `r`.`veterinarian_id` and `v`.`user_id` = `r`.`user_id`',
        ] as $join) {
            $this->assertStringContainsString($join, $sql);
        }
        // Left joins: a prescription whose pet has been deleted still prints,
        // under the name it kept.
        $this->assertStringNotContainsString('inner join', $sql);
        $this->assertStringContainsString('where `r`.`user_id` = ? and `r`.`prescription_id` = ?', $sql);
        $this->assertSame([self::TENANT, 'Q001'], $this->bindingsOf($q));
    }
}
