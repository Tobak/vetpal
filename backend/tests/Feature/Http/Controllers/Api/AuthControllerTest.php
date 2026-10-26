<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/register, /api/login, /api/logout, /api/user over HTTP with Sanctum's session login. */
class AuthControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    /** Requests from the app's own origin are "stateful" (session cookies). */
    private array $stateful = ['Referer' => 'http://localhost/'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_api_requires_login(): void
    {
        $this->getJson('/api/meta')->assertUnauthorized();
        $this->getJson('/api/records/owners')->assertUnauthorized();
        $this->deleteJson('/api/records/owners/O001')->assertUnauthorized();
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_login_user_and_logout(): void
    {
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'wrong'], $this->stateful)->assertStatus(422);
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)
            ->assertOk()->assertJsonPath('user.email', 'vet@example.com')->assertJsonMissingPath('user.password');
        $this->getJson('/api/user', $this->stateful)->assertOk()->assertJsonPath('user.name', $this->user->name);
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
    }

    public function test_login_validates_input(): void
    {
        $this->postJson('/api/login', ['email' => 'not-an-email'], $this->stateful)->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 6) as $_) {
            $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'wrong'], $this->stateful)->assertStatus(422);
        }
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertStatus(429);
    }

    public function test_sign_up_gives_an_empty_clinic_of_ones_own_and_signs_in(): void
    {
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου']); // the first user's

        $this->postJson('/api/register', ['name' => ' Νέα Κλινική ', 'email' => 'New@Example.com', 'password' => 'long-enough',
            'password_confirmation' => 'long-enough'], $this->stateful)
            ->assertCreated()->assertJsonPath('user.name', 'Νέα Κλινική')->assertJsonPath('user.email', 'new@example.com')
            ->assertJsonMissingPath('user.password');

        // Signed in straight away, into a clinic with the standard species and breeds and nothing else.
        $this->getJson('/api/user', $this->stateful)->assertOk()->assertJsonPath('user.email', 'new@example.com');
        $this->getJson('/api/records/owners', $this->stateful)->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/records/species', $this->stateful)->assertOk()->assertJsonPath('total', 8);
        $this->postJson('/api/records/owners', ['name' => 'Πρώτος πελάτης'], $this->stateful)->assertCreated()->assertJsonPath('data.owner_id', 'O001');

        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'long-enough'], $this->stateful)->assertOk();
    }

    public function test_sign_up_refuses_a_taken_email_and_bad_input(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // more tries than the limit (tested below)
        $ok = ['name' => 'X', 'email' => 'x@example.com', 'password' => 'long-enough', 'password_confirmation' => 'long-enough'];
        $this->postJson('/api/register', ['email' => 'VET@example.com'] + $ok)->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'An account with this email already exists.');
        foreach (['name' => '', 'email' => 'not-an-email', 'password' => 'short', 'password_confirmation' => 'different'] as $field => $bad) {
            $this->postJson('/api/register', [$field => $bad] + $ok)->assertUnprocessable()
                ->assertJsonValidationErrors($field === 'password_confirmation' ? 'password' : $field);
        }
        $this->assertSame(1, User::count());
    }

    public function test_sign_up_is_rate_limited(): void
    {
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/register', ['name' => 'X', 'email' => 'bad'])->assertUnprocessable();
        }
        $this->postJson('/api/register', ['name' => 'X', 'email' => 'bad'])->assertStatus(429);
    }
}
