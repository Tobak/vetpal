<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Api\ScanRelayController;
use App\Models\User;
use App\Services\ScanRelayService;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Mockery;
use Tests\TestCase;

/**
 * The scanner controller's job [455]: the desktop's session id is the
 * request's own and never the body's, and support viewing an account pairs
 * nothing.
 */
class ScanRelayControllerTest extends TestCase
{
    private function request(array $session = [], array $body = []): Request
    {
        $request = Request::create('/api/scan-pairings', 'POST', $body);
        $store = new Store('test', new ArraySessionHandler(10));
        $store->setId('ssssssssssssssssssssssssssssssssssssssss');
        foreach ($session as $k => $v) {
            $store->put($k, $v);
        }
        $request->setLaravelSession($store);
        $user = new User(['name' => 'Κτηνιατρείο']);
        $user->id = 3;
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_the_pairing_is_opened_for_the_requests_own_session(): void
    {
        $relay = Mockery::mock(ScanRelayService::class);
        $relay->shouldReceive('open')->once()
            ->with(Mockery::type(User::class), 'ssssssssssssssssssssssssssssssssssssssss')
            ->andReturn(['id' => 5, 'token' => 't', 'expires_at' => 'x']);

        $response = (new ScanRelayController)->open($this->request([], ['session_id' => 'theirs']), $relay);

        $this->assertSame(201, $response->getStatusCode());
    }

    public function test_an_impersonation_is_refused_before_the_service(): void
    {
        $relay = Mockery::mock(ScanRelayService::class);
        $relay->shouldNotReceive('open');

        $this->expectException(RecordException::class);
        (new ScanRelayController)->open($this->request(['impersonator_id' => 1]), $relay);
    }

    public function test_a_scan_passes_the_body_through(): void
    {
        $relay = Mockery::mock(ScanRelayService::class);
        $relay->shouldReceive('push')->once()->with('tok', 'dev', '123');

        $response = (new ScanRelayController)->push('tok', Request::create('/x', 'POST', ['device' => 'dev', 'code' => '123']), $relay);

        $this->assertSame(202, $response->getStatusCode());
    }
}
