<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Repositories\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/user/details, /api/user/password and /api/user/locale: the signed-in user's own settings. */
class ProfileControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    /** Requests from the app's own origin are "stateful" (session cookies). */
    private array $stateful = ['Referer' => 'http://localhost/'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic(); // vet@example.com / secret-pass
        app()->setLocale('en');
        $this->withoutMiddleware(ThrottleRequests::class); // more tries than the limits allow
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertOk();
    }

    public function test_a_new_name_needs_no_password(): void
    {
        $this->putJson('/api/user/details', ['name' => ' Κλινική Λευκός ', 'email' => 'vet@example.com'], $this->stateful)
            ->assertOk()->assertJsonPath('user.name', 'Κλινική Λευκός')->assertJsonPath('message', 'Your details were saved.');
        $this->getJson('/api/user', $this->stateful)->assertJsonPath('user.name', 'Κλινική Λευκός');
    }

    public function test_a_new_email_needs_the_current_password_and_must_be_free(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $put = fn (array $extra) => $this->putJson('/api/user/details', ['name' => 'Vet', 'email' => 'New@Example.com'] + $extra, $this->stateful);

        $put([])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $put(['current_password' => 'wrong'])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'The password is incorrect.');
        $this->putJson('/api/user/details', ['name' => 'Vet', 'email' => 'TAKEN@example.com', 'current_password' => 'secret-pass'], $this->stateful)
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'An account with this email already exists.');
        $this->assertSame('vet@example.com', $this->user->fresh()->email);

        $put(['current_password' => 'secret-pass'])->assertOk()->assertJsonPath('user.email', 'new@example.com');
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'secret-pass'], $this->stateful)->assertOk();
    }

    public function test_changing_the_password(): void
    {
        $put = fn (array $data) => $this->putJson('/api/user/password', $data, $this->stateful);
        $put(['current_password' => 'wrong', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $put(['current_password' => 'secret-pass', 'password' => 'brand-new-pass', 'password_confirmation' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $put(['current_password' => 'secret-pass', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('secret-pass', $this->user->fresh()->password));

        $put(['current_password' => 'secret-pass', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertOk()->assertJsonPath('message', 'Your password was changed. Other devices were signed out.');
        $this->getJson('/api/user', $this->stateful)->assertOk(); // this session goes on
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertUnprocessable();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'brand-new-pass'], $this->stateful)->assertOk();
    }

    public function test_other_sessions_end(): void
    {
        $other = User::factory()->create();
        $row = fn (string $id, int $user) => ['id' => $id, 'user_id' => $user, 'payload' => '', 'last_activity' => time()];
        DB::table('sessions')->insert([$row('this', $this->user->id), $row('phone', $this->user->id), $row('theirs', $other->id)]);

        $this->assertSame(1, app(UserRepository::class)->endOtherSessions($this->user->id, 'this'));
        $this->assertSame(['theirs', 'this'], DB::table('sessions')->orderBy('id')->pluck('id')->all());
    }

    public function test_the_language_is_kept_with_the_account(): void
    {
        $this->getJson('/api/user', $this->stateful)->assertJsonPath('user.locale', null);
        $this->putJson('/api/user/locale', ['locale' => 'fr'], $this->stateful)->assertUnprocessable();
        $this->putJson('/api/user/locale', ['locale' => 'el'], $this->stateful)->assertOk()->assertJsonPath('user.locale', 'el');
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertJsonPath('user.locale', 'el');
    }

    public function test_settings_need_a_login(): void
    {
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->putJson('/api/user/details', ['name' => 'X', 'email' => 'x@example.com'])->assertUnauthorized();
        $this->putJson('/api/user/password', [])->assertUnauthorized();
        $this->putJson('/api/user/locale', ['locale' => 'el'])->assertUnauthorized();
    }
}
