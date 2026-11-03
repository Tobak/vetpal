<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Services\BillingService;
use App\Services\ProfileService;
use App\Services\StorageService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Moving a clinic's own plan against the real database: the row it leaves
 * behind, and — the point of the two log lines' order — the history
 * App\Services\BillingService then reconstructs out of them.
 *
 * The clock is frozen: the account's first period runs from 1 November and it
 * is noon on the 2nd, so the move cuts that period short and starts one of its
 * own the same day.
 */
class ProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 ** 3;

    private User $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2026-11-02 12:00:00');
        $this->clinic = User::factory()->create();
        $this->clinic->forceFill(['created_at' => '2026-11-01 00:00:00', 'plan' => 'clinic'])->save();
        // What App\Http\Middleware\UseTenant does on every request: the answer a
        // move comes back with says how full the clinic is, which is per clinic.
        Tenant::set((int) $this->clinic->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): ProfileService
    {
        return app(ProfileService::class);
    }

    /** The account's log, oldest first: what changed, from what to what. */
    private function log(): array
    {
        return array_map(fn (object $e) => [$e->kind, $e->from, $e->to, (int) $e->monthly_rate_eur, (int) $e->by_user_id],
            DB::table('account_events')->where('user_id', $this->clinic->id)->orderBy('id')->get()->all());
    }

    /** The clinic's periods, oldest first, as money. */
    private function periods(): array
    {
        return array_map(fn (array $p) => [$p['from'], $p['plan'], (float) $p['plan_eur'], (float) $p['space_eur']],
            array_reverse(app(BillingService::class)->periods($this->clinic->fresh())));
    }

    public function test_the_move_is_written_as_the_clinics_own_purchase(): void
    {
        $answer = $this->service()->changePlan($this->clinic->fresh(), 'pro', 0);

        $saved = $this->clinic->fresh();
        $this->assertSame('pro', (string) $saved->plan);
        $this->assertSame([0, null], [(int) $saved->paid_blocks, $saved->storage_limit]);
        $this->assertSame('pro', $answer['plan']);
        $this->assertSame(150.0, $answer['storage']['plan_gb']);
        // One line, by the clinic itself — which is what the Log reads as by_self
        // and what App\Services\BillingService bills as the clinic's own.
        $this->assertSame([['plan', 'clinic', 'pro', 49, (int) $this->clinic->id]], $this->log());
    }

    /**
     * The move that has to take space on, end to end: the row, the two lines in
     * the order billing needs them, and the periods that come out of them.
     */
    public function test_a_move_that_takes_space_on_leaves_a_history_that_reads_back(): void
    {
        $this->service()->changePlan($this->clinic->fresh(), 'basic', 1);

        $saved = $this->clinic->fresh();
        $this->assertSame(['basic', 1, (int) (55 * self::GB)],
            [(string) $saved->plan, (int) $saved->paid_blocks, (int) $saved->storage_limit]);
        // Space first, plan second: see App\Services\ProfileService::changePlan.
        $this->assertSame([
            ['space', '0', '1', 19, (int) $this->clinic->id],
            ['plan', 'clinic', 'basic', 19, (int) $this->clinic->id],
        ], $this->log());

        // And read back: the period that was running was on Clinic with no space,
        // charged for the one day it lasted; the new one is Basic with the block,
        // charged whole — the block from the moment it was taken on, which is
        // half a day into a 30-day period.
        $this->assertSame([
            ['2026-11-01', 'clinic', round(29 / 30, 2), 0.0],
            ['2026-11-02', 'basic', 15.0, round(4 * 29.5 / 30, 2)],
        ], $this->periods());
    }

    public function test_moving_plan_keeps_the_room_an_administrator_gave(): void
    {
        // 150 GB allowed on Clinic with nothing bought: 100 GB of it is a gift.
        $this->clinic->forceFill(['storage_limit' => 150 * self::GB])->save();
        $this->service()->changePlan($this->clinic->fresh(), 'basic', 0);

        // Basic's own 5 GB, and the gift still on top of it.
        $this->assertSame((int) (105 * self::GB), (int) $this->clinic->fresh()->storage_limit);
        // The gift is not a sale, so it is in no rate: Basic alone.
        $this->assertSame(StorageService::planPrice('basic'), (int) $this->log()[0][3]);
    }
}
