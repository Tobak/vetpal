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

    public function test_the_name_is_saved_on_its_own(): void
    {
        $this->putJson('/api/user/details', ['name' => ' Κλινική Λευκός '], $this->stateful)
            ->assertOk()->assertJsonPath('user.name', 'Κλινική Λευκός')->assertJsonPath('message', 'Your details were saved.');
        $this->getJson('/api/user', $this->stateful)->assertJsonPath('user.name', 'Κλινική Λευκός');
    }

    /** The email an account signs in with can't be changed through the app at all. */
    public function test_the_email_cant_be_changed(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $put = fn (array $data) => $this->putJson('/api/user/details', $data, $this->stateful);
        $refused = 'The email you sign in with can’t be changed here. Write to us and we will change it for you.';

        // A different one is refused — free or taken, with the right password or without.
        $put(['name' => 'Vet', 'email' => 'New@Example.com'])->assertUnprocessable()->assertJsonPath('errors.email.0', $refused);
        $put(['name' => 'Vet', 'email' => 'taken@example.com'])->assertUnprocessable()->assertJsonPath('errors.email.0', $refused);
        $put(['name' => 'Vet', 'email' => 'new@example.com', 'current_password' => 'secret-pass'])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', $refused);
        // An empty one is no email at all (the framework turns it to null): nothing changes.
        $put(['name' => 'Vet', 'email' => ''])->assertOk();
        $this->assertSame('vet@example.com', $this->user->fresh()->email);

        // Its own, sent by an older app in an open tab, is no change: the name is saved.
        $put(['name' => 'Vet', 'email' => 'VET@Example.com'])->assertOk()->assertJsonPath('user.email', 'vet@example.com');
        $this->assertSame(['Vet', 'vet@example.com'], [$this->user->fresh()->name, $this->user->fresh()->email]);

        // Not even the repository every other change goes through will write one.
        app(UserRepository::class)->update($this->user->fresh(), ['name' => 'Still us', 'email' => 'sneaky@example.com']);
        $this->assertSame(['Still us', 'vet@example.com'], [$this->user->fresh()->name, $this->user->fresh()->email]);

        // And the account still signs in with the email it had.
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'secret-pass'], $this->stateful)->assertUnprocessable();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertOk();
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

        // An administrator may charge it for more blocks than it could add itself;
        // it still can't undercut that rate by saving its own slider lower.
        $this->user->refresh()->forceFill(['paid_blocks' => 40])->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->getJson('/api/user/storage')->assertOk()
            ->assertJsonPath('storage.min_gb', 2150)   // Pro's 150 GB + the 40 blocks charged for
            ->assertJsonPath('storage.max_gb', 2150)   // and no room below it to drop to
            ->assertJsonPath('storage.blocks', 40);
        foreach ([400, 1150, 2149.99] as $under) {
            $this->putJson('/api/user/storage', ['gb' => $under])->assertUnprocessable();
        }
        $this->assertSame(40, (int) $this->user->fresh()->paid_blocks);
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
