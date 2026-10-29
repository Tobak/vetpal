<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\SmsService;
use App\Support\PasswordPolicy;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/user/details, /api/user/password, /api/user/locale, /api/user/storage and /api/user/sms: the signed-in user's own settings. */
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
        $chosen = 'Thalassa-Petra-74'; // long, mixed case, a number, and about nothing of theirs
        $put = fn (array $data) => $this->putJson('/api/user/password', $data, $this->stateful);
        $put(['current_password' => 'wrong', 'password' => $chosen, 'password_confirmation' => $chosen])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $put(['current_password' => 'secret-pass', 'password' => $chosen, 'password_confirmation' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('secret-pass', $this->user->fresh()->password));

        $put(['current_password' => 'secret-pass', 'password' => $chosen, 'password_confirmation' => $chosen])
            ->assertOk()->assertJsonPath('message', 'Your password was changed. Other devices were signed out.');
        $this->getJson('/api/user', $this->stateful)->assertOk(); // this session goes on
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertUnprocessable();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => $chosen], $this->stateful)->assertOk();
    }

    /**
     * What a password has to be (App\Support\PasswordPolicy): long enough, of
     * both cases with a number, not built out of the account's own name or
     * email, and no longer than bcrypt itself reads.
     */
    public function test_a_password_has_to_measure_up(): void
    {
        $put = fn (string $password) => $this->putJson('/api/user/password',
            ['current_password' => 'secret-pass', 'password' => $password, 'password_confirmation' => $password], $this->stateful);

        $refused = [
            'Short-1a',                          // under ten characters
            'thalassa-petra-74',                 // no capital
            'THALASSA-PETRA-74',                 // no small letter
            'Thalassa-Petra-Vouno',              // no number
            '1234567890123',                     // no letters at all
            'Vetpal-Clinic-2026',                // the app's own name
            'vet@example.com-2026A',             // the email it signs in with
            str_repeat('Aa1', 25),               // 75 characters: past what bcrypt reads
        ];
        foreach ($refused as $password) {
            $put($password)->assertUnprocessable()->assertJsonValidationErrors('password');
        }
        // A word of the account's own name is the first thing anyone would try.
        $this->user->forceFill(['name' => 'Lefkos Clinic'])->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $put('Lefkos-Horizon-71')->assertUnprocessable()->assertJsonValidationErrors('password');

        // A password that has turned up in a breach is refused too. The check is
        // faked for tests (Tests\TestCase), so here it is made to say the opposite.
        $this->app->bind(UncompromisedVerifier::class, fn () => new class implements UncompromisedVerifier
        {
            public function verify($data): bool
            {
                return false; // as if every password had leaked
            }
        });
        $put('Kymata-Sti-Stegi-91')->assertUnprocessable()->assertJsonValidationErrors('password');

        // None of them went through: the old password still signs in.
        $this->assertTrue(Hash::check('secret-pass', $this->user->fresh()->password));

        // One that measures up (with the breach check back to saying yes), and the
        // hint that says what was asked for.
        $this->dontAskAboutBreaches();
        $this->assertSame('At least 10 characters, with upper and lower case and a number', PasswordPolicy::hint());
        $put('Kymata-Sti-Stegi-91')->assertOk();
        $this->assertTrue(Hash::check('Kymata-Sti-Stegi-91', $this->user->fresh()->password));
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

    /**
     * SMS are ordered in packages, they add up, they never expire — and the
     * clinic is only ever told how many it has left, never how many it has
     * sent (that is for the administration pages).
     */
    public function test_the_clinic_orders_sms_and_is_told_only_what_it_has_left(): void
    {
        $sms = fn () => $this->getJson('/api/user/sms')->assertOk();
        $sms()->assertJsonPath('sms.left', 0)
            // The packages from plans.txt, in the order they are sold.
            ->assertJsonPath('sms.packages', [
                ['sms' => 100, 'price_eur' => 6],
                ['sms' => 500, 'price_eur' => 27],
                ['sms' => 1000, 'price_eur' => 50],
            ]);
        $this->assertSame(['left', 'packages'], array_keys($sms()->json('sms')));

        // A package ordered: nothing is charged yet, and they add up.
        $this->postJson('/api/user/sms', ['sms' => 500])->assertOk()
            ->assertJsonPath('message', 'Your SMS were added.')->assertJsonPath('sms.left', 500);
        $this->postJson('/api/user/sms', ['sms' => 100])->assertOk()->assertJsonPath('sms.left', 600);
        $this->assertSame([600, 0], [(int) $this->user->fresh()->sms_credits, (int) $this->user->fresh()->sms_used]);

        // Only the packages we sell — nothing a clinic makes up for itself.
        foreach ([0, 50, 600, 1001, -500, 'all of them', null] as $bad) {
            $this->postJson('/api/user/sms', ['sms' => $bad])->assertUnprocessable();
        }
        $this->assertSame(600, (int) $this->user->fresh()->sms_credits);

        // Messages sent come off what it has left; what it sent stays ours to see.
        app(SmsService::class)->spend($this->user->id, 250);
        $this->assertSame(['left' => 350], array_intersect_key($sms()->json('sms'), ['left' => 0]));
        $this->assertSame(['left', 'packages'], array_keys($sms()->json('sms')));
    }

    /**
     * What the clinic is told its charging periods come to: the one that is
     * running first, as it is heading (the sums themselves are
     * Tests\Feature\Services\BillingServiceTest).
     */
    public function test_the_clinic_sees_what_each_period_comes_to(): void
    {
        // Opened on the first of this month, so the whole month is its own.
        $this->user->forceFill(['created_at' => date('Y-m-01 00:00:00')])->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $money = fn (array $m) => array_map('floatval', [$m['plan_eur'], $m['space_eur'], $m['sms_eur'], $m['total_eur']]);

        $bills = $this->getJson('/api/user/bills')->assertOk()->json('data');
        $this->assertNotEmpty($bills);
        // The period that is running: a month from the day it was opened, on Basic,
        // with no space bought and no SMS ordered.
        $this->assertSame(date('Y-m-01'), $bills[0]['from']);
        $this->assertTrue($bills[0]['estimate']);
        $this->assertSame('basic', $bills[0]['plan']);
        $this->assertSame([15.0, 0.0, 0.0, 15.0], $money($bills[0]));

        // A package it orders today counts in this period, at its own price.
        $this->postJson('/api/user/sms', ['sms' => 100])->assertOk();
        $this->assertSame([15.0, 0.0, 6.0, 21.0], $money($this->getJson('/api/user/bills')->assertOk()->json('data.0')));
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
        $this->getJson('/api/user/sms')->assertUnauthorized();
        $this->getJson('/api/user/bills')->assertUnauthorized();
        $this->postJson('/api/user/sms', ['sms' => 100])->assertUnauthorized();
    }
}
