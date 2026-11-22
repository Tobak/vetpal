<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Repositories\UserRepository;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * A phone lent to a desktop as its scanner [455], over the API: the desktop
 * pairs, one phone claims, its codes reach that desktop's poll once, and the
 * pairing ends with the session it serves — signed out, or put out by a newer
 * sign-in where the site allows one login.
 */
class ScanRelayControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const FROM_APP = ['Referer' => 'http://localhost/'];

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
    }

    /**
     * Signed in, and the session **kept**: the test client sends no cookie of
     * its own, so every request would otherwise start a session of its own —
     * and a pairing is one session's.
     */
    private function signIn(): void
    {
        $cookie = $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], self::FROM_APP)
            ->assertOk()->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCredentials()->withCookie((string) config('session.cookie'), (string) $cookie->getValue());
    }

    /** @return array{id: int, token: string} */
    private function pair(): array
    {
        $this->signIn();

        return $this->postJson('/api/scan-pairings', [], self::FROM_APP)->assertCreated()->json();
    }

    public function test_a_phone_claims_the_pairing_and_its_codes_reach_the_desktop_once(): void
    {
        $pairing = $this->pair();
        $this->getJson('/api/scan-pairings/'.$pairing['id'], self::FROM_APP)->assertOk()->assertExactJson(['phone' => false, 'codes' => []]);

        $this->getJson('/api/phone-scan/'.$pairing['token'], self::FROM_APP)->assertOk()
            ->assertJson(['claimed' => false, 'clinic' => $this->user->clinicName()]);
        $device = $this->postJson('/api/phone-scan/'.$pairing['token'].'/claim', [], self::FROM_APP)->assertCreated()->json('device');
        $this->postJson('/api/phone-scan/'.$pairing['token'], ['device' => $device, 'code' => "0105012345678900\x1D10AB12"], self::FROM_APP)->assertStatus(202);
        $this->postJson('/api/phone-scan/'.$pairing['token'], ['device' => $device, 'code' => '4006381333931'], self::FROM_APP)->assertStatus(202);

        $this->getJson('/api/scan-pairings/'.$pairing['id'], self::FROM_APP)->assertOk()
            ->assertExactJson(['phone' => true, 'codes' => ["0105012345678900\x1D10AB12", '4006381333931']]);
        $this->getJson('/api/scan-pairings/'.$pairing['id'], self::FROM_APP)->assertOk()->assertJsonPath('codes', []);
        $this->assertSame(0, DB::table('scan_codes')->count());
    }

    public function test_a_second_phone_and_a_wrong_device_are_turned_away(): void
    {
        $pairing = $this->pair();
        $this->postJson('/api/phone-scan/'.$pairing['token'].'/claim', [], self::FROM_APP)->assertCreated();

        $this->postJson('/api/phone-scan/'.$pairing['token'].'/claim', [], self::FROM_APP)->assertStatus(409);
        $this->postJson('/api/phone-scan/'.$pairing['token'], ['device' => str_repeat('a', 64), 'code' => '123'], self::FROM_APP)->assertStatus(403);
        $this->assertSame(0, DB::table('scan_codes')->count());
    }

    public function test_a_token_of_the_wrong_shape_never_reaches_a_controller(): void
    {
        $this->getJson('/api/phone-scan/not-a-token', self::FROM_APP)->assertNotFound();
        $this->getJson('/api/phone-scan/'.str_repeat('f', 64), self::FROM_APP)->assertNotFound();
    }

    /**
     * Pairing again replaces the session's last pairing, whose poll is then a 404 —
     * which is what the desktop reads as «paired no longer». Another person's
     * or another session's pairing is narrowed away the same way
     * (Tests\Feature\Repositories\ScanRelayRepositoryTest).
     */
    public function test_pairing_again_ends_the_last_pairing(): void
    {
        $first = $this->pair();
        $second = $this->postJson('/api/scan-pairings', [], self::FROM_APP)->assertCreated()->json();

        $this->getJson('/api/scan-pairings/'.$first['id'], self::FROM_APP)->assertNotFound();
        $this->getJson('/api/scan-pairings/'.$second['id'], self::FROM_APP)->assertOk();
        $this->deleteJson('/api/scan-pairings/'.$second['id'], [], self::FROM_APP)->assertNoContent();
        $this->assertSame(0, DB::table('scan_pairings')->count());
    }

    public function test_signing_out_ends_the_pairing(): void
    {
        $pairing = $this->pair();
        $this->postJson('/api/logout', [], self::FROM_APP)->assertNoContent();

        $this->assertSame(0, DB::table('scan_pairings')->count());
        $this->getJson('/api/phone-scan/'.$pairing['token'], self::FROM_APP)->assertNotFound();
    }

    public function test_a_newer_sign_in_ends_it_where_the_site_allows_one_login(): void
    {
        app(SettingService::class)->setSingleSession(true);
        $pairing = $this->pair();
        $this->getJson('/api/phone-scan/'.$pairing['token'], self::FROM_APP)->assertOk();

        app(UserRepository::class)->stampSession($this->user->id, str_repeat('c', 40));

        $this->getJson('/api/phone-scan/'.$pairing['token'], self::FROM_APP)->assertNotFound();
    }

    public function test_an_administrator_viewing_the_account_pairs_nothing(): void
    {
        $this->signIn();
        $this->withSession(['impersonator_id' => 1])->postJson('/api/scan-pairings', [], self::FROM_APP)->assertForbidden();
    }
}
