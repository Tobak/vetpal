<?php

namespace Tests\Feature\Repositories;

use App\Repositories\ScanRelayRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** The scanner pairings [455] against a real database: claimed once, codes taken once, cascades. */
class ScanRelayRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const AT = '2026-11-22 08:00:00';

    private ScanRelayRepository $pairings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->pairings = new ScanRelayRepository;
    }

    public function test_a_pairing_is_claimed_once_and_its_codes_are_taken_once(): void
    {
        $id = $this->pairings->open($this->user->id, 'sess', 'hash', '2026-11-22 20:00:00', self::AT);

        $this->assertTrue($this->pairings->claim($id, 'dev-1'));
        $this->assertFalse($this->pairings->claim($id, 'dev-2'));
        $this->pairings->push($id, 'one', self::AT);
        $this->pairings->push($id, 'two', self::AT);

        $this->assertSame(2, $this->pairings->waiting($id));
        $this->assertSame(['one', 'two'], $this->pairings->take($id));
        $this->assertSame([], $this->pairings->take($id));
    }

    public function test_another_session_reads_nothing_and_closing_takes_the_codes(): void
    {
        $id = $this->pairings->open($this->user->id, 'sess', 'hash', '2026-11-22 20:00:00', self::AT);
        $this->pairings->push($id, 'one', self::AT);

        $this->assertNull($this->pairings->mine($id, $this->user->id, 'other', self::AT));
        $this->assertNotNull($this->pairings->mine($id, $this->user->id, 'sess', self::AT));
        $this->pairings->closeSession($this->user->id, 'sess');

        $this->assertSame(0, DB::table('scan_codes')->count());
    }
}
