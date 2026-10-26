<?php

namespace Tests\Unit\Services;

use App\Repositories\RecordRepository;
use App\Services\VatNumberService;
use App\Support\VatNumber;
use Closure;
use Mockery;
use Tests\TestCase;

class VatNumberServiceTest extends TestCase
{
    public function test_fills_only_missing_numbers_valid_and_unique(): void
    {
        $records = Mockery::mock(RecordRepository::class);
        $records->shouldReceive('columnsById')->with('owners', ['vat_number'])->andReturn([
            'O002' => ['owner_id' => 'O002', 'vat_number' => null],
            'O001' => ['owner_id' => 'O001', 'vat_number' => '094019245'],
            'O003' => ['owner_id' => 'O003', 'vat_number' => null],
        ]);
        $records->shouldReceive('transaction')->andReturnUsing(fn (Closure $work) => $work());
        $given = [];
        $records->shouldReceive('update')->twice()->andReturnUsing(function ($table, $id, $data) use (&$given) {
            $this->assertSame('owners', $table);
            $given[$id] = $data['vat_number'];

            return 1;
        });

        $this->assertSame(2, (new VatNumberService($records))->fillMissing());
        $this->assertSame(['O002', 'O003'], array_keys($given)); // O001 kept its number
        foreach ($given as $vat) {
            $this->assertTrue(VatNumber::isValid($vat), $vat);
            $this->assertStringStartsWith('1', $vat);
        }
        $this->assertCount(3, array_unique([...array_values($given), '094019245']));
    }
}
