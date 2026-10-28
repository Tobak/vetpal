<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Repositories\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/user/details, /api/user/password, /api/user/locale and /api/user/storage: the signed-in user's own settings. */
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

    /**
     * The clinic adds room to its plan itself, in blocks, and can never go
     * below what its plan comes with. Nothing is charged for it yet.
     */
    public function test_the_clinic_adds_its_own_space_down_to_its_plans_at_least(): void
    {
        $gb = 1024 * 1024 * 1024;
        $this->getJson('/api/user/storage')->assertOk()
            ->assertJsonPath('storage.plan_gb', 5)      // Basic
            ->assertJsonPath('storage.min_gb', 5)
            ->assertJsonPath('storage.max_gb', 1005)    // 20 blocks of 50 GB above the plan
            ->assertJsonPath('storage.block_gb', 50)
            ->assertJsonPath('storage.block_price_eur', 4)
            ->assertJsonPath('storage.plan_price_eur', 15)   // Basic, from plans.txt
            ->assertJsonPath('storage.limit', 5 * $gb)
            ->assertJsonPath('storage.used', 0)
            ->assertJsonPath('storage.blocks', 0);

        // Two blocks on top of the plan's 5 GB: the clinic's own choice, so it is charged for.
        $this->putJson('/api/user/storage', ['gb' => 105])->assertOk()
            ->assertJsonPath('message', 'Your space was saved.')
            ->assertJsonPath('storage.limit', 105 * $gb)
            ->assertJsonPath('storage.blocks', 2);
        $saved = $this->user->fresh();
        $this->assertSame([105 * $gb, 2], [(int) $saved->storage_limit, (int) $saved->paid_blocks]);

        // Space taken on is not given back here: the floor is now what it has.
        $this->getJson('/api/user/storage')->assertOk()->assertJsonPath('storage.min_gb', 105);
        foreach ([5, 55, 104.99, 0, -1, 1006, 'lots', 50.555] as $bad) {
            $this->putJson('/api/user/storage', ['gb' => $bad])->assertUnprocessable();
        }
        $saved = $this->user->fresh();
        $this->assertSame([105 * $gb, 2], [(int) $saved->storage_limit, (int) $saved->paid_blocks]);

        // Upwards is fine, and the blocks follow.
        $this->putJson('/api/user/storage', ['gb' => 205])->assertOk()->assertJsonPath('storage.blocks', 4);

        // Room an administrator gave on top is kept when the clinic buys more.
        $this->user->refresh()->forceFill(['storage_limit' => 900 * $gb])->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->putJson('/api/user/storage', ['gb' => 255])->assertOk()
            ->assertJsonPath('storage.limit', 900 * $gb)   // not reduced to 255
            ->assertJsonPath('storage.blocks', 5);         // but charged for what it chose

        // On a bigger plan the floor and the ceiling move with it.
        $this->user->plan = 'pro';
        $this->user->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        // The ceiling moves with the plan; the floor stays what the clinic bought.
        $this->getJson('/api/user/storage')->assertOk()
            ->assertJsonPath('storage.plan_gb', 150)
            ->assertJsonPath('storage.min_gb', 400)       // 150 + the 5 blocks it has
            ->assertJsonPath('storage.max_gb', 1150)
            ->assertJsonPath('storage.plan_price_eur', 49);
        $this->putJson('/api/user/storage', ['gb' => 150])->assertUnprocessable();
        $this->putJson('/api/user/storage', ['gb' => 400])->assertOk()->assertJsonPath('storage.blocks', 5);
    }

    public function test_settings_need_a_login(): void
    {
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->putJson('/api/user/details', ['name' => 'X', 'email' => 'x@example.com'])->assertUnauthorized();
        $this->putJson('/api/user/password', [])->assertUnauthorized();
        $this->putJson('/api/user/locale', ['locale' => 'el'])->assertUnauthorized();
        $this->getJson('/api/user/storage')->assertUnauthorized();
        $this->putJson('/api/user/storage', ['gb' => 100])->assertUnauthorized();
    }
}
