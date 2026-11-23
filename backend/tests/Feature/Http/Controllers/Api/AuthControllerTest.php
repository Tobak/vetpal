<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Support\ClearCachedFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/login, /api/logout, /api/user over HTTP with Sanctum's session login. */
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
            ->assertOk()->assertJsonPath('user.email', 'vet@example.com')->assertJsonMissingPath('user.password')
            ->assertHeader('Clear-Site-Data', '"cache"'); // nothing of the last person at this browser
        $this->getJson('/api/user', $this->stateful)->assertOk()->assertJsonPath('user.name', $this->user->name);
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent()->assertHeader('Clear-Site-Data', '"cache"');
    }

    public function test_a_browser_whose_cache_was_cleared_once_signs_in_without_clearing_it_again(): void
    {
        // The flag cookie is sent back as it was set: unencrypted (bootstrap/app.php).
        $this->withUnencryptedCookie(ClearCachedFiles::COOKIE, '1')->withCredentials()
            ->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)
            ->assertOk()->assertHeaderMissing('Clear-Site-Data');
    }

    public function test_login_keeps_the_pages_language_with_the_account(): void
    {
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful + ['X-Locale' => 'es'])
            ->assertOk()->assertJsonPath('user.locale', 'es');
        $this->assertSame('es', $this->user->fresh()->locale);
    }

    public function test_login_validates_input(): void
    {
        $this->postJson('/api/login', ['email' => 'not-an-email'], $this->stateful)->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_sign_up_is_closed(): void
    {
        // Public registration was removed: there is no /api/register route, so
        // nothing can create an account over HTTP (see routes/api.php).
        $this->postJson('/api/register', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'long-enough',
            'password_confirmation' => 'long-enough'], $this->stateful)->assertNotFound();
        $this->assertSame(1, User::count());
    }
}
