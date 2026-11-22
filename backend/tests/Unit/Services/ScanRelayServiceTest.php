<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ScanRelayRepository;
use App\Services\ScanRelayService;
use App\Services\SettingService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A phone lent as a scanner [455], without a database. The rules worth
 * pinning: only hashes reach the repository, a scan needs the claimed
 * device's secret, and a pairing whose session was put out is gone.
 */
class ScanRelayServiceTest extends TestCase
{
    private MockInterface&ScanRelayRepository $pairings;

    private MockInterface&SettingService $settings;

    private ScanRelayService $relay;

    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pairings = Mockery::mock(ScanRelayRepository::class);
        $this->settings = Mockery::mock(SettingService::class);
        $this->settings->shouldReceive('singleSession')->andReturn(false)->byDefault();
        $this->relay = new ScanRelayService($this->pairings, $this->settings);
    }

    private function person(?string $session = 'sess'): User
    {
        $user = new User(['name' => 'Κτηνιατρείο']);
        $user->id = 3;
        $user->active = true;
        $user->is_admin = false;
        $user->session_id = $session;

        return $user;
    }

    private function pairing(?string $device = null): object
    {
        return (object) ['id' => 5, 'user_id' => 3, 'session_id' => 'sess', 'device' => $device, 'expires_at' => '2026-11-22 20:00:00'];
    }

    private function found(object $pairing, ?User $person = null): void
    {
        $this->pairings->shouldReceive('byToken')->with(hash('sha256', self::TOKEN), Mockery::type('string'))->andReturn($pairing);
        $this->pairings->shouldReceive('person')->with(3)->andReturn($person ?? $this->person());
    }

    public function test_the_token_goes_out_and_only_its_hash_is_kept(): void
    {
        $kept = null;
        $this->pairings->shouldReceive('open')->once()
            ->andReturnUsing(function (int $user, string $session, string $hash) use (&$kept) {
                $kept = $hash;

                return 5;
            });

        $opened = $this->relay->open($this->person(), 'sess');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $opened['token']);
        $this->assertSame(hash('sha256', $opened['token']), $kept);
    }

    public function test_a_scan_without_the_claimed_devices_secret_is_refused(): void
    {
        $this->found($this->pairing(hash('sha256', 'right')));
        $this->pairings->shouldNotReceive('push');

        try {
            $this->relay->push(self::TOKEN, 'wrong', '123');
            $this->fail('A stranger scanned.');
        } catch (RecordException $e) {
            $this->assertSame(403, $e->status);
        }
    }

    public function test_a_scan_with_it_is_queued(): void
    {
        $this->found($this->pairing(hash('sha256', 'right')));
        $this->pairings->shouldReceive('waiting')->with(5)->andReturn(0);
        $this->pairings->shouldReceive('push')->once()->with(5, '4006381333931', Mockery::type('string'));

        $this->relay->push(self::TOKEN, 'right', " 4006381333931\r\n");
    }

    public function test_a_session_put_out_by_a_newer_sign_in_lends_nothing(): void
    {
        $this->settings->shouldReceive('singleSession')->andReturn(true);
        $this->found($this->pairing(), $this->person('newer'));

        $this->expectException(RecordException::class);
        $this->relay->look(self::TOKEN);
    }

    public function test_with_many_logins_allowed_a_newer_sign_in_changes_nothing(): void
    {
        $this->found($this->pairing(), $this->person('newer'));

        $this->assertFalse($this->relay->look(self::TOKEN)['claimed']);
    }

    public function test_a_token_of_another_shape_is_never_looked_up(): void
    {
        $this->pairings->shouldNotReceive('byToken');

        $this->expectException(RecordException::class);
        $this->relay->claim('nope');
    }
}
