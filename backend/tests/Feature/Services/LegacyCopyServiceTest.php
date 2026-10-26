<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Services\LegacyCopyService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesLegacyDatabase;
use Tests\TestCase;

/** Copies from a throwaway legacy database (never the real `vetpal`). */
class LegacyCopyServiceTest extends TestCase
{
    use RefreshDatabase, UsesLegacyDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLegacyDatabase();
        $this->seedLegacyClinic();
        Tenant::set(User::factory()->create()->id); // copied into this user's clinic
    }

    public function test_copies_all_records_and_is_safe_to_repeat(): void
    {
        $result = app(LegacyCopyService::class)->copyAll();
        $this->assertSame(['copied' => 1, 'total' => 1], $result['patients']);
        $this->assertDatabaseHas('patients', ['patient_id' => 'P001', 'name' => 'Λούνα', 'breed_id' => 'B001', 'microchip' => 'GR1']);
        $this->assertDatabaseHas('clinical_history', ['record_id' => 'H001', 'appointment_id' => 'A001', 'diagnosis' => 'Υγιές']);

        // Changes in the legacy database overwrite on a second run; nothing is duplicated.
        DB::connection('legacy')->table('owners')->where('owner_id', 'O001')->update(['name' => 'Μαρία Π.']);
        $again = app(LegacyCopyService::class)->copyAll();
        $this->assertSame(['copied' => 1, 'total' => 1], $again['owners']);
        $this->assertSame('Μαρία Π.', DB::table('owners')->value('name'));
    }
}
