<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Services\OrderService;
use App\Services\StorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * /api/user/sms, /api/user/storage, /api/user/plan and
 * /api/user/orders/{token}: buying a package of SMS, more space or a plan,
 * and paying for any of the three at the same page.
 */
class OrderControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    /** Requests from the app's own origin are "stateful" (session cookies). */
    private array $stateful = ['Referer' => 'http://localhost/'];

    /** Two blocks on top of Basic's 5 GB. */
    private const GB = 105;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic(); // vet@example.com / secret-pass
        app()->setLocale('en');
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertOk();
    }

    /** Pick a package and hand back the token of the page it is paid at. */
    private function pick(int $sms = 500): string
    {
        return $this->postJson('/api/user/sms', ['sms' => $sms])->assertOk()->json('order.token');
    }

    /** Take space on and hand back the same. */
    private function pickSpace(float $gb = self::GB): string
    {
        return $this->postJson('/api/user/storage', ['gb' => $gb])->assertOk()->json('order.token');
    }

    private function left(): int
    {
        return (int) $this->getJson('/api/user/sms')->assertOk()->json('sms.left');
    }

    private function blocks(): int
    {
        return (int) $this->getJson('/api/user/storage')->assertOk()->json('storage.blocks');
    }

    public function test_picking_a_package_answers_a_payment_address_and_adds_nothing(): void
    {
        $answer = $this->postJson('/api/user/sms', ['sms' => 500])->assertOk();

        $answer->assertJsonPath('order.kind', 'sms')->assertJsonPath('order.sms', 500)
            ->assertJsonPath('order.price_eur', 38);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $answer->json('order.token'));
        // Nothing until it is paid for — the whole point of the change.
        $this->assertSame(0, $this->left());
        $this->assertSame(0, DB::table('account_events')->where('user_id', $this->user->id)->count());
    }

    public function test_taking_space_on_answers_a_payment_address_and_adds_nothing(): void
    {
        $answer = $this->postJson('/api/user/storage', ['gb' => self::GB])->assertOk();

        $answer->assertJsonPath('order.kind', 'space')->assertJsonPath('order.blocks', 2)
            ->assertJsonPath('order.extra_gb', 100)->assertJsonPath('order.gb', 105)
            // €4 a block a month, so two blocks for what is left of a month that
            // has only just begun: under the €8 and more than nothing.
            ->assertJsonPath('order.monthly_eur', 2 * StorageService::BLOCK_PRICE_EUR);
        $paid = (float) $answer->json('order.price_eur');
        $this->assertGreaterThan(0, $paid);
        $this->assertLessThanOrEqual(2 * StorageService::BLOCK_PRICE_EUR, $paid);
        // The last day of the period that is running, which is a month from the
        // day the account was opened — today, for a clinic made by the seeder.
        $this->assertSame(now()->startOfDay()->addMonthNoOverflow()->subDay()->format('Y-m-d'),
            $answer->json('order.until'));

        $this->assertSame(0, $this->blocks());
        $this->assertSame(0, DB::table('account_events')->where('user_id', $this->user->id)->count());
    }

    public function test_the_payment_page_can_be_read_then_paid(): void
    {
        $token = $this->pick();

        $this->getJson("/api/user/orders/$token")->assertOk()
            ->assertExactJson(['order' => ['kind' => 'sms', 'sms' => 500, 'price_eur' => 38]]);
        // Reading what it is for pays nothing.
        $this->assertSame(0, $this->left());

        $this->postJson("/api/user/orders/$token/pay")->assertOk()
            ->assertJsonPath('message', 'Your SMS were added.')
            ->assertJsonPath('kind', 'sms')
            ->assertJsonPath('sms.left', 500);
        $this->assertSame(500, $this->left());
    }

    public function test_the_space_page_can_be_read_then_paid(): void
    {
        $token = $this->pickSpace();

        $this->getJson("/api/user/orders/$token")->assertOk()
            ->assertJsonPath('order.kind', 'space')->assertJsonPath('order.gb', 105);
        // Reading what it is for buys nothing.
        $this->assertSame(0, $this->blocks());

        $this->postJson("/api/user/orders/$token/pay")->assertOk()
            ->assertJsonPath('message', 'Your space was saved.')
            ->assertJsonPath('kind', 'space')
            ->assertJsonPath('storage.blocks', 2);
        // The allowance is the space that was sold, and the clinic is charged for it.
        $this->assertSame(2, $this->blocks());
        $this->assertSame(105.0, round((int) $this->user->fresh()->storage_limit / 1024 ** 3, 2));
    }

    public function test_the_plan_page_can_be_read_then_paid(): void
    {
        $token = $this->postJson('/api/user/plan', ['plan' => 'pro'])->assertOk()
            ->assertJsonPath('order.kind', 'plan')
            ->assertJsonPath('order.plan', 'pro')
            ->assertJsonPath('order.price_eur', 49)   // a whole month, paid in advance
            ->assertJsonPath('order.monthly_eur', 49)
            ->json('order.token');

        $this->getJson("/api/user/orders/$token")->assertOk()
            ->assertJsonPath('order.kind', 'plan')->assertJsonPath('order.plan', 'pro');
        // Reading what it is for changes no plan.
        $this->assertSame('basic', (string) $this->user->fresh()->plan);

        $this->postJson("/api/user/orders/$token/pay")->assertOk()
            ->assertJsonPath('message', 'Your plan was changed.')
            ->assertJsonPath('kind', 'plan')
            ->assertJsonPath('plan', 'pro')
            ->assertJsonPath('storage.plan_gb', 150);
        $this->assertSame('pro', (string) $this->user->fresh()->plan);
    }

    public function test_the_plan_the_clinic_is_on_and_the_trial_are_both_refused(): void
    {
        foreach (['basic', 'trial', 'gold', '', null, 5] as $bad) {
            $this->postJson('/api/user/plan', ['plan' => $bad])->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame('basic', (string) $this->user->fresh()->plan);
    }

    public function test_paying_twice_is_refused_and_adds_the_package_once(): void
    {
        $token = $this->pick(100);
        $this->postJson("/api/user/orders/$token/pay")->assertOk();

        $this->postJson("/api/user/orders/$token/pay")->assertStatus(409)
            ->assertJsonPath('message', 'This payment has already been made.');

        $this->assertSame(100, $this->left());
    }

    public function test_an_order_can_be_walked_away_from(): void
    {
        $token = $this->pickSpace();

        $this->deleteJson("/api/user/orders/$token")->assertOk()
            ->assertJsonPath('message', 'The order was cancelled.');

        $this->getJson("/api/user/orders/$token")->assertStatus(404);
        $this->assertSame(0, $this->blocks());
    }

    public function test_an_order_past_its_time_is_refused(): void
    {
        $token = $this->pick();

        $this->travel(OrderService::MINUTES + 1)->minutes();

        $this->postJson("/api/user/orders/$token/pay")->assertStatus(410);
        $this->assertSame(0, $this->left());
    }

    public function test_only_the_packages_we_sell_can_be_picked(): void
    {
        foreach ([0, 50, 600, 1001, -500, 'all of them', null] as $bad) {
            $this->postJson('/api/user/sms', ['sms' => $bad])->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_only_space_a_clinic_may_set_itself_can_be_taken_on(): void
    {
        // Below what its plan comes with, above what it may add itself, not a
        // number at all — and the space it already has, which sells nothing.
        foreach ([4, 0, -50, 'lots', null, 5 + 21 * StorageService::BLOCK_GB, 5] as $bad) {
            $this->postJson('/api/user/storage', ['gb' => $bad])->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('orders')->count());
    }

    /**
     * A token not of the shape one is minted in never reaches a controller:
     * the route itself refuses it.
     */
    public function test_a_malformed_token_is_a_404_from_the_route(): void
    {
        foreach ([str_repeat('a', 63), str_repeat('a', 65), str_repeat('A', 64), str_repeat('z', 64), '../../user', '1 or 1=1'] as $bad) {
            $token = rawurlencode($bad);
            $this->getJson("/api/user/orders/$token")->assertNotFound();
            $this->postJson("/api/user/orders/$token/pay")->assertNotFound();
            $this->deleteJson("/api/user/orders/$token")->assertNotFound();
        }
    }

    public function test_another_clinics_payment_address_is_not_found(): void
    {
        $token = $this->pick();
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->app['auth']->forgetGuards();

        $other = $this->otherClinic();
        $this->postJson('/api/login', ['email' => $other->email, 'password' => 'secret-pass'], $this->stateful)->assertOk();

        $this->getJson("/api/user/orders/$token")->assertStatus(404);
        $this->postJson("/api/user/orders/$token/pay")->assertStatus(404);
        $this->assertSame(0, (int) $this->user->fresh()->sms_credits);
    }

    public function test_buying_needs_a_login(): void
    {
        $token = $this->pick();
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise

        $this->postJson('/api/user/sms', ['sms' => 500])->assertUnauthorized();
        $this->postJson('/api/user/storage', ['gb' => self::GB])->assertUnauthorized();
        $this->getJson('/api/user/plans')->assertUnauthorized();
        $this->postJson('/api/user/plan', ['plan' => 'pro'])->assertUnauthorized();
        $this->getJson("/api/user/orders/$token")->assertUnauthorized();
        $this->postJson("/api/user/orders/$token/pay")->assertUnauthorized();
        $this->deleteJson("/api/user/orders/$token")->assertUnauthorized();
    }
}
