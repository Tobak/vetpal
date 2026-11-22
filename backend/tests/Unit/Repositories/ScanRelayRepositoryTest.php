<?php

namespace Tests\Unit\Repositories;

use App\Repositories\ScanRelayRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The phone-as-scanner pairings [455], as prepared: every value a binding, the
 * desktop's reads narrowed by person **and** session, and the claim one
 * conditional statement.
 */
class ScanRelayRepositoryTest extends TestCase
{
    use CapturesQueries;

    private ScanRelayRepository $pairings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pairings = new ScanRelayRepository;
    }

    public function test_opening_clears_the_run_out_and_the_sessions_last_first(): void
    {
        $queries = $this->captureQueries(fn () => $this->pairings->open(3, 'sess', 'hash', '2026-11-22 20:00:00', '2026-11-22 08:00:00'));

        $this->assertCount(3, $queries);
        $this->assertStringContainsString('delete from `scan_pairings` where `expires_at` <= ?', $queries[0]['query']);
        $this->assertStringContainsString('delete from `scan_pairings` where `user_id` = ? and `session_id` = ?', $queries[1]['query']);
        $this->assertSame([3, 'sess'], $queries[1]['bindings']);
        $this->assertStringContainsString('insert into `scan_pairings`', $queries[2]['query']);
        $this->assertContains('hash', $queries[2]['bindings']);
    }

    public function test_the_desktop_reads_its_own_pairing_by_person_and_session(): void
    {
        $queries = $this->captureQueries(fn () => $this->pairings->mine(5, 3, 'sess', '2026-11-22 08:00:00'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`id` = ? and `user_id` = ? and `session_id` = ? and `expires_at` > ?', $sql);
        $this->assertSame([5, 3, 'sess', '2026-11-22 08:00:00'], $this->bindingsOf($queries));
    }

    public function test_the_phone_finds_it_by_the_hash_of_its_token(): void
    {
        $queries = $this->captureQueries(fn () => $this->pairings->byToken('abc', '2026-11-22 08:00:00'));

        $this->assertStringContainsString('`token` = ? and `expires_at` > ?', $this->sqlOf($queries));
        $this->assertSame(['abc', '2026-11-22 08:00:00'], $this->bindingsOf($queries));
    }

    /** One statement on a row still unclaimed: of two phones, exactly one is it. */
    public function test_claiming_is_one_conditional_update(): void
    {
        $queries = $this->captureQueries(fn () => $this->pairings->claim(5, 'dev'));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('update `scan_pairings` set `device` = ? where `id` = ? and `device` is null', $this->sqlOf($queries));
        $this->assertSame(['dev', 5], $this->bindingsOf($queries));
    }

    public function test_a_code_is_bound_and_signing_out_closes_by_person_and_session(): void
    {
        $queries = $this->captureQueries(function () {
            $this->pairings->push(5, "01\x1D10AB", '2026-11-22 08:00:00');
            $this->pairings->closeSession(3, 'sess');
        });

        $this->assertStringContainsString('insert into `scan_codes`', $queries[0]['query']);
        $this->assertContains("01\x1D10AB", $queries[0]['bindings']);
        $this->assertStringContainsString('delete from `scan_pairings` where `user_id` = ? and `session_id` = ?', $queries[1]['query']);
    }
}
