<?php

namespace Tests\Unit\Repositories;

use App\Repositories\VetAccountRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class VetAccountRepositoryTest extends TestCase
{
    use CapturesQueries;

    /** One of this clinic's vets, the code bound — never written into the SQL. */
    public function test_a_vet_is_read_from_this_clinic_only(): void
    {
        $q = $this->captureQueries(fn () => (new VetAccountRepository)->vet("V001' OR '1'='1"));

        $this->assertCount(1, $q);
        $this->assertStringContainsString('from `veterinarians`', $q[0]['query']);
        $this->assertStringNotContainsString('V001', $q[0]['query']);
        $this->assertSame([self::TENANT, "V001' OR '1'='1"], $q[0]['bindings']);
    }

    public function test_names_are_read_from_this_clinic_with_every_code_bound(): void
    {
        $q = $this->captureQueries(fn () => (new VetAccountRepository)->names(['V001', 'V002']));

        $this->assertStringContainsString('`veterinarian_id` in (?, ?)', $q[0]['query']);
        $this->assertSame([self::TENANT, 'V001', 'V002'], $q[0]['bindings']);
    }

    public function test_no_codes_ask_nothing(): void
    {
        $this->assertSame([], $this->captureQueries(fn () => (new VetAccountRepository)->names([])));
    }
}
