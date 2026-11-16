<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Api\PortalPushController;
use App\Models\PortalUser;
use App\Repositories\PushSubscriptionRepository;
use App\Services\PortalAuthService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

/**
 * The controller on its own: that the account a device is filed under is the
 * **signed-in** one and never anything in the body, and that a key pair being
 * absent closes the door rather than storing a row nothing could ever be sent
 * to.
 */
class PortalPushControllerTest extends TestCase
{
    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->pushIsOn();
    }

    public function test_the_device_is_filed_under_the_signed_in_account(): void
    {
        $devices = Mockery::mock(PushSubscriptionRepository::class);
        // Not the 99 in the body: who may be told is never the request's to say.
        $devices->shouldReceive('put')->once()->with(4, self::ENDPOINT, 'a-public-key', 'a-secret');

        $response = (new PortalPushController)->store(
            $this->request(['portal_user_id' => 99] + $this->subscription()), $this->auth(4), $devices);

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_with_no_keys_nothing_is_stored_at_all(): void
    {
        config(['webpush.public_key' => '', 'webpush.private_key' => '']);
        $devices = Mockery::mock(PushSubscriptionRepository::class);
        $devices->shouldNotReceive('put');

        $this->expectException(RecordException::class);
        (new PortalPushController)->store($this->request($this->subscription()), $this->auth(4), $devices);
    }

    public function test_a_body_that_is_not_a_subscription_is_refused(): void
    {
        $devices = Mockery::mock(PushSubscriptionRepository::class);
        $devices->shouldNotReceive('put');

        $this->expectException(ValidationException::class);
        (new PortalPushController)->store($this->request([]), $this->auth(4), $devices);
    }

    public function test_unlisting_names_the_account_as_well_as_the_endpoint(): void
    {
        $devices = Mockery::mock(PushSubscriptionRepository::class);
        $devices->shouldReceive('forget')->once()->with(4, self::ENDPOINT)->andReturn(1);

        $response = (new PortalPushController)->off(
            $this->request(['endpoint' => self::ENDPOINT]), $this->auth(4), $devices);

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_the_count_is_the_accounts_own(): void
    {
        $devices = Mockery::mock(PushSubscriptionRepository::class);
        $devices->shouldReceive('countFor')->once()->with(4)->andReturn(2);

        $response = (new PortalPushController)->index($this->auth(4), $devices);

        $this->assertSame(['devices' => 2], $response->getData(true));
    }

    /* ----------------------------------------------------------------- bits */

    private function auth(int $id): PortalAuthService
    {
        $user = new PortalUser;
        $user->id = $id;
        $auth = Mockery::mock(PortalAuthService::class);
        $auth->shouldReceive('current')->andReturn($user);

        return $auth;
    }

    private function request(array $body): Request
    {
        return Request::create('/api/portal/push', 'POST', [], [], [],
            ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));
    }

    /** @return array<string, mixed> */
    private function subscription(): array
    {
        return ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'a-public-key', 'auth' => 'a-secret']];
    }
}
