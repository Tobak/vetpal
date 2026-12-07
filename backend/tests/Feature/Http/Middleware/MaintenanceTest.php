<?php

namespace Tests\Feature\Http\Middleware;

use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Maintenance: GET /status, PATCH /admin/maintenance, and who the clinic API
 * still answers — and beside it the panel's other switch, **one login per
 * account** [285] (PATCH /admin/single-session), which is the same kind of
 * thing: a row of `settings` that only an administrator may write, read by a
 * middleware of its own (Tests\Feature\Http\Middleware\EnsureSingleSessionTest).
 */
class MaintenanceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic(); // vet@example.com: an ordinary account
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->is_admin = true;
        $this->admin->save();
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin, 'sanctum');
    }

    /**
     * One login per account is switched the same way and by the same people,
     * and the panel reads it back out of its own bootstrap — which is the one
     * place it is said, there being no public `/status` for it: it is about
     * being signed in, and the login page says nothing about it beforehand.
     */
    public function test_only_an_administrator_can_switch_one_login_per_account(): void
    {
        $this->patchJson('/api/admin/single-session', ['on' => true])->assertUnauthorized();
        $this->api()->patchJson('/api/admin/single-session', ['on' => true])->assertForbidden();
        $this->assertFalse(app(SettingService::class)->singleSession());

        $this->admin()->patchJson('/api/admin/single-session', ['on' => true])
            ->assertOk()->assertJsonPath('single_session', true)
            ->assertJsonPath('message', 'One login per account: signing in anywhere ends the session before it.');
        $this->admin()->getJson('/api/admin/bootstrap')->assertOk()->assertJsonPath('single_session', true);

        $this->admin()->patchJson('/api/admin/single-session', ['on' => false])
            ->assertOk()->assertJsonPath('single_session', false);
        $this->admin()->getJson('/api/admin/bootstrap')->assertOk()->assertJsonPath('single_session', false);
    }

    /** Sign-up is switched the same way, and said on the public /status the login page reads. */
    public function test_only_an_administrator_can_open_sign_up(): void
    {
        $this->getJson('/api/status')->assertOk()->assertJsonPath('registration', false);
        $this->patchJson('/api/admin/registration', ['on' => true])->assertUnauthorized();
        $this->api()->patchJson('/api/admin/registration', ['on' => true])->assertForbidden();
        $this->assertFalse(app(SettingService::class)->registration());

        $this->admin()->patchJson('/api/admin/registration', ['on' => true])
            ->assertOk()->assertJsonPath('registration', true)
            ->assertJsonPath('message', 'Anyone can now create a clinic account.');
        $this->admin()->getJson('/api/admin/bootstrap')->assertOk()->assertJsonPath('registration', true);
        $this->getJson('/api/status')->assertJsonPath('registration', true);

        $this->admin()->patchJson('/api/admin/registration', ['on' => false])
            ->assertOk()->assertJsonPath('registration', false);
        $this->getJson('/api/status')->assertJsonPath('registration', false);
    }

    public function test_status_is_public_and_says_whether_the_site_is_in_maintenance(): void
    {
        $this->getJson('/api/status')->assertOk()->assertJsonPath('maintenance', false);

        app(SettingService::class)->setMaintenance(true);

        $this->getJson('/api/status')->assertOk()->assertJsonPath('maintenance', true);
    }

    public function test_only_an_administrator_can_switch_maintenance_on_and_off(): void
    {
        $this->patchJson('/api/admin/maintenance', ['on' => true])->assertUnauthorized();
        $this->api()->patchJson('/api/admin/maintenance', ['on' => true])->assertForbidden();
        $this->getJson('/api/status')->assertJsonPath('maintenance', false);

        $this->admin()->patchJson('/api/admin/maintenance', ['on' => true])->assertOk()->assertJsonPath('maintenance', true);
        $this->getJson('/api/status')->assertJsonPath('maintenance', true);

        $this->admin()->patchJson('/api/admin/maintenance', ['on' => false])->assertOk()->assertJsonPath('maintenance', false);
        $this->getJson('/api/status')->assertJsonPath('maintenance', false);
    }

    public function test_in_maintenance_the_clinic_api_is_503_for_an_account_but_not_for_an_administrator(): void
    {
        $this->api()->getJson('/api/records/owners')->assertOk();

        app(SettingService::class)->setMaintenance(true);

        // The account is shut out of its clinic...
        $this->api()->getJson('/api/records/owners')->assertStatus(503)
            ->assertJsonPath('message', 'VetPal is being maintained right now. Please try again shortly.');
        $this->api()->getJson('/api/meta')->assertStatus(503);
        $this->api()->postJson('/api/records/owners', ['name' => 'Νέος'])->assertStatus(503);

        // The administrator keeps working, or nobody could switch maintenance off again.
        $this->admin()->getJson('/api/admin/accounts')->assertOk();
        $this->admin()->patchJson('/api/admin/maintenance', ['on' => false])->assertOk();
        $this->api()->getJson('/api/records/owners')->assertOk();
    }

    public function test_in_maintenance_an_account_can_still_sign_in_see_itself_and_sign_out(): void
    {
        $stateful = ['Referer' => 'http://localhost/'];
        app(SettingService::class)->setMaintenance(true);

        // Signing in is not blocked: the app has to learn who it is before it can
        // decide between the maintenance page and the clinic — and an administrator
        // signs in the same way.
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $stateful)->assertOk();
        $this->getJson('/api/user', $stateful)->assertOk()->assertJsonPath('user.email', 'vet@example.com');
        // But its clinic is closed.
        $this->getJson('/api/records/owners', $stateful)->assertStatus(503);
        $this->postJson('/api/logout', [], $stateful)->assertNoContent();
    }

    public function test_the_login_form_sends_an_account_to_the_maintenance_page_and_an_administrator_to_the_app(): void
    {
        app(SettingService::class)->setMaintenance(true);
        $token = fn () => $this->getJson('/api/csrf-token')->json('token');

        // An ordinary account signs in and lands on the maintenance page, not the app.
        $this->post('/login', ['_token' => $token(), 'base' => '/vetpal/', 'return' => '/records/owners',
            'email' => 'vet@example.com', 'password' => 'secret-pass'])
            ->assertRedirect('/vetpal/maintenance');
        $this->post('/logout');

        // An administrator goes where they were headed.
        $this->post('/login', ['_token' => $token(), 'base' => '/vetpal/', 'return' => '/admin',
            'email' => 'admin@example.com', 'password' => 'password'])
            ->assertRedirect('/vetpal/admin');
    }

    public function test_maintenance_survives_as_a_setting(): void
    {
        $this->admin()->patchJson('/api/admin/maintenance', ['on' => true])->assertOk();

        $this->assertDatabaseHas('settings', ['key' => 'maintenance', 'value' => '1']);
        // A fresh service (a later request) reads it back from the table.
        $this->assertTrue(app(SettingService::class)->maintenance());
    }
}
