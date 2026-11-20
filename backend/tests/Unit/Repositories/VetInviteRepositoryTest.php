<?php

namespace Tests\Unit\Repositories;

use App\Repositories\VetInviteRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class VetInviteRepositoryTest extends TestCase
{
    use CapturesQueries;

    /** The clinic's own appointment, every join on the code **and** the clinic, the code bound. */
    public function test_find_reads_one_appointment_of_this_clinic_with_its_vet(): void
    {
        $q = $this->captureQueries(fn () => (new VetInviteRepository)->find("A001' OR '1'='1"));
        $sql = $this->sqlOf($q);

        $this->assertStringContainsString('from `appointments` as `a`', $sql);
        $this->assertStringContainsString('left join `veterinarians` as `v` on `v`.`veterinarian_id` = `a`.`veterinarian_id` and `v`.`user_id` = `a`.`user_id`', $sql);
        $this->assertStringContainsString('left join `patients` as `p` on `p`.`patient_id` = `a`.`patient_id` and `p`.`user_id` = `a`.`user_id`', $sql);
        $this->assertStringContainsString('`v`.`email` as `vet_email`', $sql);
        $this->assertStringNotContainsString("A001'", $sql);
        $this->assertSame([self::TENANT, "A001' OR '1'='1"], $this->bindingsOf($q));
    }

    public function test_stamp_marks_this_clinics_appointment_only(): void
    {
        $q = $this->captureQueries(fn () => (new VetInviteRepository)->stamp('A001', '2026-11-20 10:00:00', 'g@example.com', 'Γιώργος'));

        $this->assertCount(1, $q);
        $this->assertStringContainsString('update `appointments` set `vet_invited_at` = ?, `vet_invited_to` = ?, `vet_invited_name` = ?', $q[0]['query']);
        $this->assertSame(['2026-11-20 10:00:00', 'g@example.com', 'Γιώργος', self::TENANT, 'A001'], $q[0]['bindings']);
    }

    public function test_clear_forgets_who_had_it(): void
    {
        $q = $this->captureQueries(fn () => (new VetInviteRepository)->clear('A001'));

        $this->assertStringContainsString('update `appointments` set `vet_invited_at` = ?, `vet_invited_to` = ?, `vet_invited_name` = ?', $q[0]['query']);
        $this->assertSame([null, null, null, self::TENANT, 'A001'], $q[0]['bindings']);
    }

    public function test_another_vet_is_read_from_this_clinic_only(): void
    {
        $q = $this->captureQueries(fn () => (new VetInviteRepository)->vet('V002'));

        $this->assertStringContainsString('from `veterinarians`', $q[0]['query']);
        $this->assertSame([self::TENANT, 'V002'], $q[0]['bindings']);
    }
}
