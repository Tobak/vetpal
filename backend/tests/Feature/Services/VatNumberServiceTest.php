<?php

namespace Tests\Feature\Services;

use App\Services\VatNumberService;
use App\Support\VatNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class VatNumberServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_gives_every_owner_a_valid_unique_number_and_keeps_existing_ones(): void
    {
        foreach (range(1, 30) as $i) {
            $this->create('owners', ['name' => "Owner $i"]);
        }
        DB::table('owners')->where('owner_id', 'O005')->update(['vat_number' => '094019245']);
        $service = app(VatNumberService::class);

        $this->assertSame(29, $service->fillMissing());
        $numbers = DB::table('owners')->pluck('vat_number', 'owner_id');
        $this->assertSame('094019245', $numbers['O005']);
        $this->assertCount(30, $numbers->filter()->unique());
        $this->assertTrue($numbers->every(fn ($vat) => VatNumber::isValid($vat)));

        $this->assertSame(0, $service->fillMissing()); // nothing left to fill
        $this->assertEquals($numbers, DB::table('owners')->pluck('vat_number', 'owner_id'));
    }
}
