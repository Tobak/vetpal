<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\ScanRelayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A phone lent as a scanner [455] against a real database: pairing, claiming, codes, running out. */
class ScanRelayServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const SESSION = 'ssssssssssssssssssssssssssssssssssssssss';

    private ScanRelayService $relay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->relay = app(ScanRelayService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_hashes_are_kept_and_a_session_holds_one_pairing(): void
    {
        $first = $this->relay->open($this->user, self::SESSION);
        $second = $this->relay->open($this->user, self::SESSION);

        $row = DB::table('scan_pairings')->sole();
        $this->assertSame($second['id'], (int) $row->id);
        $this->assertSame(hash('sha256', $second['token']), $row->token);
        $this->expectException(RecordException::class);
        $this->relay->look($first['token']);
    }

    public function test_codes_go_to_the_poll_once_and_control_characters_but_gs_are_dropped(): void
    {
        $pairing = $this->relay->open($this->user, self::SESSION);
        $device = $this->relay->claim($pairing['token']);
        $this->relay->push($pairing['token'], $device, "  01\x1D10AB\x07\n ");

        $this->assertSame(['phone' => true, 'codes' => ["01\x1D10AB"]], $this->relay->poll($this->user, self::SESSION, $pairing['id']));
        $this->assertSame([], $this->relay->poll($this->user, self::SESSION, $pairing['id'])['codes']);
    }

    public function test_a_desktop_that_stops_asking_is_not_filled_up(): void
    {
        $pairing = $this->relay->open($this->user, self::SESSION);
        $device = $this->relay->claim($pairing['token']);
        for ($i = 0; $i < ScanRelayService::MAX_WAITING; $i++) {
            $this->relay->push($pairing['token'], $device, 'code'.$i);
        }

        try {
            $this->relay->push($pairing['token'], $device, 'one too many');
            $this->fail('A full queue took another code.');
        } catch (RecordException $e) {
            $this->assertSame(429, $e->status);
        }
    }

    public function test_a_pairing_runs_out_after_a_working_day(): void
    {
        Carbon::setTestNow('2026-11-22 08:00:00');
        $pairing = $this->relay->open($this->user, self::SESSION);
        Carbon::setTestNow('2026-11-22 20:00:01');

        try {
            $this->relay->poll($this->user, self::SESSION, $pairing['id']);
            $this->fail('A run-out pairing was polled.');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->expectException(RecordException::class);
        $this->relay->look($pairing['token']);
    }

    public function test_a_switched_off_account_lends_no_scanner(): void
    {
        $pairing = $this->relay->open($this->user, self::SESSION);
        DB::table('users')->where('id', $this->user->id)->update(['active' => false]);

        $this->expectException(RecordException::class);
        $this->relay->look($pairing['token']);
    }
}
