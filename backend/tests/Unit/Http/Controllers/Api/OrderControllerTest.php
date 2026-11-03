<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\OrderController;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

/**
 * The thin half of buying: what reaches the service and what comes back out
 * as JSON, for both kinds.
 */
class OrderControllerTest extends TestCase
{
    private const TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    private User $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->clinic = new User;
        $this->clinic->id = 7;
    }

    /** A request signed in as the clinic's own account holder. */
    private function request(string $uri, string $method = 'GET', array $body = []): Request
    {
        $request = Request::create($uri, $method, $body);
        $request->setUserResolver(fn () => $this->clinic);

        return $request;
    }

    public function test_the_package_picked_is_passed_through_as_it_came(): void
    {
        $orders = Mockery::mock(OrderService::class);
        // Raw, unvalidated: which packages exist is the service's rule, as on
        // every other route about money.
        $orders->shouldReceive('startSms')->once()->with($this->clinic, '500')
            ->andReturn(['token' => self::TOKEN, 'kind' => 'sms', 'sms' => 500, 'price_eur' => 38.0]);

        $response = (new OrderController)->sms($this->request('/api/user/sms', 'POST', ['sms' => '500']), $orders);

        // A whole number of euro goes over the wire as one: json_encode writes
        // 38.0 as 38, and the page reads either the same way.
        $this->assertSame(['order' => ['token' => self::TOKEN, 'kind' => 'sms', 'sms' => 500, 'price_eur' => 38]],
            $response->getData(true));
        // No message: the app goes to the payment page at once.
        $this->assertArrayNotHasKey('message', $response->getData(true));
    }

    public function test_the_space_asked_for_is_passed_through_as_it_came(): void
    {
        $orders = Mockery::mock(OrderService::class);
        // The range it may set itself, and what the rest of the period comes to,
        // are the service's business as well.
        $orders->shouldReceive('startSpace')->once()->with($this->clinic, '105')
            ->andReturn(['token' => self::TOKEN, 'kind' => 'space', 'gb' => 105.0, 'extra_gb' => 100.0,
                'blocks' => 2, 'price_eur' => 7.6, 'monthly_eur' => 8, 'until' => '2026-11-30']);

        $response = (new OrderController)->space($this->request('/api/user/storage', 'POST', ['gb' => '105']), $orders);

        $data = $response->getData(true);
        $this->assertSame(['space', 7.6, 8, '2026-11-30'],
            [$data['order']['kind'], $data['order']['price_eur'], $data['order']['monthly_eur'], $data['order']['until']]);
        $this->assertArrayNotHasKey('message', $data);
    }

    public function test_the_plan_picked_is_passed_through_as_it_came(): void
    {
        $orders = Mockery::mock(OrderService::class);
        // Raw again: which plans we sell, and what space has to come with the
        // move, are App\Services\PlanService's rules and not the route's.
        $orders->shouldReceive('startPlan')->once()->with($this->clinic, 'clinic')
            ->andReturn(['token' => self::TOKEN, 'kind' => 'plan', 'plan' => 'clinic', 'gb' => 50.0,
                'extra_gb' => 0.0, 'blocks' => 0, 'price_eur' => 29.0, 'monthly_eur' => 29, 'until' => '2026-12-01']);

        $response = (new OrderController)->plan($this->request('/api/user/plan', 'POST', ['plan' => 'clinic']), $orders);

        $data = $response->getData(true);
        $this->assertSame(['plan', 'clinic', 29, 29, '2026-12-01'], [$data['order']['kind'], $data['order']['plan'],
            $data['order']['price_eur'], $data['order']['monthly_eur'], $data['order']['until']]);
        $this->assertArrayNotHasKey('message', $data);
    }

    public function test_what_the_page_is_for_never_echoes_the_token_back(): void
    {
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('look')->once()->with($this->clinic, self::TOKEN)
            ->andReturn(['kind' => 'sms', 'sms' => 500, 'price_eur' => 38.0]);

        $response = (new OrderController)->show($this->request('/api/user/orders/'.self::TOKEN), $orders, self::TOKEN);

        $data = $response->getData(true);
        $this->assertSame(['order' => ['kind' => 'sms', 'sms' => 500, 'price_eur' => 38]], $data);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($data));
    }

    public function test_paying_answers_the_message_of_its_kind_and_what_the_clinic_now_has(): void
    {
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('pay')->once()->with($this->clinic, self::TOKEN)
            ->andReturn(['kind' => 'sms', 'sms' => ['left' => 500, 'packages' => [['sms' => 100, 'price_eur' => 8]]]]);

        $response = (new OrderController)->pay(
            $this->request('/api/user/orders/'.self::TOKEN.'/pay', 'POST'), $orders, self::TOKEN);

        $data = $response->getData(true);
        $this->assertSame('Your SMS were added.', $data['message']);
        $this->assertSame(500, $data['sms']['left']);
    }

    public function test_paying_for_space_answers_the_space_message(): void
    {
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('pay')->once()->with($this->clinic, self::TOKEN)
            ->andReturn(['kind' => 'space', 'storage' => ['blocks' => 2, 'limit' => 112742891520]]);

        $response = (new OrderController)->pay(
            $this->request('/api/user/orders/'.self::TOKEN.'/pay', 'POST'), $orders, self::TOKEN);

        $data = $response->getData(true);
        $this->assertSame('Your space was saved.', $data['message']);
        $this->assertSame(2, $data['storage']['blocks']);
        $this->assertArrayNotHasKey('sms', $data);
    }

    public function test_paying_for_a_plan_answers_the_plan_message(): void
    {
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('pay')->once()->with($this->clinic, self::TOKEN)
            ->andReturn(['kind' => 'plan', 'plan' => 'clinic', 'storage' => ['blocks' => 0, 'limit' => 53687091200]]);

        $response = (new OrderController)->pay(
            $this->request('/api/user/orders/'.self::TOKEN.'/pay', 'POST'), $orders, self::TOKEN);

        $data = $response->getData(true);
        $this->assertSame('Your plan was changed.', $data['message']);
        $this->assertSame('clinic', $data['plan']);
        $this->assertArrayNotHasKey('sms', $data);
    }

    public function test_no_card_detail_ever_reaches_the_service(): void
    {
        // The boxes on the page are there to look like a gateway. Even if a
        // request carried them, paying takes the token in the address and
        // nothing else — this test is what keeps it that way.
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('pay')->once()->with($this->clinic, self::TOKEN)
            ->andReturn(['kind' => 'sms', 'sms' => ['left' => 100, 'packages' => []]]);

        (new OrderController)->pay(
            $this->request('/api/user/orders/'.self::TOKEN.'/pay', 'POST',
                ['card' => '4111111111111111', 'cvc' => '123', 'expiry' => '12/30', 'sms' => 1000, 'gb' => 500]),
            $orders, self::TOKEN);
    }

    public function test_cancelling_answers_its_own_message(): void
    {
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('cancel')->once()->with($this->clinic, self::TOKEN);

        $response = (new OrderController)->cancel(
            $this->request('/api/user/orders/'.self::TOKEN, 'DELETE'), $orders, self::TOKEN);

        $this->assertSame(['message' => 'The order was cancelled.'], $response->getData(true));
    }

    /**
     * The clinic's row and not the signed-in one: the money is the account
     * holder's, and a colleague's own row carries no counters and no plan.
     */
    public function test_the_clinics_row_is_what_is_asked_not_the_signed_in_one(): void
    {
        $owner = new User;
        $owner->id = 7;
        $colleague = Mockery::mock(User::class)->makePartial();
        $colleague->shouldReceive('clinicRow')->andReturn($owner);

        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('startSms')->once()->with($owner, 100)
            ->andReturn(['token' => self::TOKEN, 'kind' => 'sms', 'sms' => 100, 'price_eur' => 8.0]);
        $orders->shouldReceive('startSpace')->once()->with($owner, 105)
            ->andReturn(['token' => self::TOKEN, 'kind' => 'space', 'gb' => 105.0, 'extra_gb' => 100.0,
                'blocks' => 2, 'price_eur' => 7.6, 'monthly_eur' => 8, 'until' => '2026-11-30']);
        $orders->shouldReceive('startPlan')->once()->with($owner, 'pro')
            ->andReturn(['token' => self::TOKEN, 'kind' => 'plan', 'plan' => 'pro', 'gb' => 150.0,
                'extra_gb' => 0.0, 'blocks' => 0, 'price_eur' => 49.0, 'monthly_eur' => 49, 'until' => '2026-12-01']);

        foreach ([['/api/user/sms', ['sms' => 100], 'sms'], ['/api/user/storage', ['gb' => 105], 'space'],
            ['/api/user/plan', ['plan' => 'pro'], 'plan']] as [$uri, $body, $method]) {
            $request = Request::create($uri, 'POST', $body);
            $request->setUserResolver(fn () => $colleague);
            (new OrderController)->{$method}($request, $orders);
        }
    }
}
