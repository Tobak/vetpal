<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\SmsService;
use App\Services\SubscriptionService;
use App\Support\PasswordPolicy;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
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

    /**
     * What to call the reader [236], beside the name and nothing like it: the
     * name is the practice's as often as a person's and is what gets printed,
     * this is a first name and only ever greets — so it rides on the same
     * request, is trimmed the same way, and is the **signed-in** row's own.
     *
     * Empty is the normal state of it and is stored as nothing, so the
     * dashboard's greeting falls back to the name; nothing sent at all (an
     * older app in a tab left open) leaves what is stored alone, rather than
     * clearing a name the reader never meant to clear.
     */
    public function test_what_to_call_the_reader_is_saved_beside_the_name(): void
    {
        $put = fn (array $data) => $this->putJson('/api/user/details', $data, $this->stateful);

        $put(['name' => 'Κλινική Λευκός', 'nickname' => ' Μαρία '])->assertOk()->assertJsonPath('user.nickname', 'Μαρία');
        $this->getJson('/api/user', $this->stateful)->assertJsonPath('user.nickname', 'Μαρία');

        // Not sent: left as it was, with the name still saved.
        $put(['name' => 'Lefkos Clinic'])->assertOk()->assertJsonPath('user.nickname', 'Μαρία')
            ->assertJsonPath('user.name', 'Lefkos Clinic');

        // Emptied: nothing, not '' — the greeting reads it as "they haven't said".
        $put(['name' => 'Lefkos Clinic', 'nickname' => '  '])->assertOk()->assertJsonPath('user.nickname', null);
        $this->assertNull($this->user->fresh()->nickname);

        // 50 characters is a first name; a letterhead is the box above.
        $put(['name' => 'Lefkos Clinic', 'nickname' => str_repeat('α', 51)])->assertUnprocessable()
            ->assertJsonPath('user', null);
        $put(['name' => 'Lefkos Clinic', 'nickname' => str_repeat('α', 50)])->assertOk();
    }

    /** Every colleague in the clinic has their own: it is the signed-in row and not the clinic's. */
    public function test_what_to_call_a_colleague_is_their_own(): void
    {
        $this->putJson('/api/user/details', ['name' => 'Lefkos Clinic', 'nickname' => 'Maria'], $this->stateful)->assertOk();
        $colleague = $this->subUser();

        // Nothing of the owner's: not the nickname, while the clinic is still theirs.
        // Their own payload carries nothing of the owner's but the clinic: the
        // name beside it is the practice's, the nickname is not.
        $this->apiAs($colleague)->putJson('/api/user/details', ['name' => $colleague->name])
            ->assertOk()->assertJsonPath('user.nickname', null)->assertJsonPath('user.clinic', 'Lefkos Clinic');
        $this->apiAs($colleague)->putJson('/api/user/details', ['name' => $colleague->name, 'nickname' => 'Nikos'])
            ->assertOk()->assertJsonPath('user.nickname', 'Nikos');

        $this->assertSame(['Maria', 'Nikos'], [$this->user->fresh()->nickname, $colleague->fresh()->nickname]);
    }

    /**
     * The practice's letterhead, which heads every prescription it prints: the
     * boxes are tidied the way an owner's own are (digits only in a phone, an
     * ΑΦΜ without its EL prefix), an empty one is stored as nothing, and a
     * wrong ΑΦΜ is refused in the words a record's would be.
     */
    public function test_the_practice_details_are_saved_tidied_and_checked(): void
    {
        $this->putJson('/api/user/practice', ['clinic_name' => ' Κτηνιατρείο Λευκός ',
            'address' => ' Λ. Αλεξάνδρας 12 ', 'town' => 'Αθήνα',
            'postal_code' => '11473', 'phone' => '210 654 3210', 'vat_number' => 'EL094014201'], $this->stateful)
            ->assertOk()
            ->assertJsonPath('user.practice.clinic_name', 'Κτηνιατρείο Λευκός')
            ->assertJsonPath('user.practice.address', 'Λ. Αλεξάνδρας 12')
            ->assertJsonPath('user.practice.phone', '2106543210')
            ->assertJsonPath('user.practice.vat_number', '094014201');

        $this->getJson('/api/user', $this->stateful)->assertJsonPath('user.practice.town', 'Αθήνα');

        // Emptied: the sheet then says less rather than printing a blank line.
        $this->putJson('/api/user/practice', ['clinic_name' => '', 'address' => '', 'town' => '', 'postal_code' => '',
            'phone' => '', 'vat_number' => ''], $this->stateful)
            ->assertOk()->assertJsonPath('user.practice.address', null)->assertJsonPath('user.practice.vat_number', null)
            // And an emptied name is the account's own again [330].
            ->assertJsonPath('user.practice.clinic_name', null)
            ->assertJsonPath('user.clinic', $this->user->fresh()->name);

        $this->putJson('/api/user/practice', ['vat_number' => '123456789'], $this->stateful)
            ->assertUnprocessable()->assertJsonPath('errors.vat_number.0', "VAT number: invalid VAT number '123456789' (9 digits)");
    }

    /**
     * **What the practice is called** [330]: the account holder types it, and
     * it is what the app then calls the clinic — the line under whoever is
     * signed in at the foot of the rail, the head of the conversation, and the
     * name on what is printed. A colleague **reads** it, on the same payload
     * every page already has, and writes nothing (the test below).
     *
     * The account's own name is left alone by it: that is who holds the
     * account, and it is what a message in the chat is signed with.
     */
    public function test_the_clinic_is_named_by_its_own_name_and_a_colleague_reads_it(): void
    {
        $this->putJson('/api/user/practice', ['clinic_name' => 'Κτηνιατρείο Λευκός'], $this->stateful)
            ->assertOk()->assertJsonPath('user.clinic', 'Κτηνιατρείο Λευκός')
            ->assertJsonPath('user.name', $this->user->name);
        $this->assertSame('Κτηνιατρείο Λευκός', $this->user->fresh()->clinic_name);

        // The sheets it prints are headed with it too (User::letterhead).
        $this->assertSame('Κτηνιατρείο Λευκός', $this->user->fresh()->letterhead()['name']);

        // Longer than a name may be: refused, as the name beside it is.
        $this->putJson('/api/user/practice', ['clinic_name' => str_repeat('α', 101)], $this->stateful)
            ->assertUnprocessable();
        $this->assertSame('Κτηνιατρείο Λευκός', $this->user->fresh()->clinic_name);

        $colleague = $this->subUser();
        // Read off their own payload, which every page of theirs already has
        // (the one this very request answers with, as the test above does).
        $this->apiAs($colleague)->putJson('/api/user/details', ['name' => $colleague->name])
            ->assertOk()->assertJsonPath('user.clinic', 'Κτηνιατρείο Λευκός')
            ->assertJsonPath('user.practice.clinic_name', 'Κτηνιατρείο Λευκός')
            // Their own name is their own, and is not the clinic's.
            ->assertJsonPath('user.name', $colleague->name);
    }

    /** They are the clinic's, so they are the account holder's to set. */
    public function test_a_colleague_cannot_set_the_practice_details(): void
    {
        $colleague = $this->subUser();
        $this->apiAs($colleague)->putJson('/api/user/practice', ['town' => 'Πάτρα',
            'clinic_name' => 'Του συναδέλφου'])->assertForbidden();
        $this->assertNull($this->user->fresh()->town);
        $this->assertNull($this->user->fresh()->clinic_name);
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
     * below what its plan comes with. Taking it on is a payment now
     * (Tests\Feature\Http\Controllers\Api\OrderControllerTest), so each step
     * here picks the space and pays for it; what this route still answers is
     * what the clinic has.
     */
    public function test_the_clinic_takes_on_its_own_space_down_to_its_plans_at_least(): void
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
        $this->takeOn(105)
            ->assertJsonPath('message', 'Your space was saved.')
            ->assertJsonPath('storage.limit', 105 * $gb)
            ->assertJsonPath('storage.blocks', 2);
        $saved = $this->user->fresh();
        $this->assertSame([105 * $gb, 2], [(int) $saved->storage_limit, (int) $saved->paid_blocks]);

        // Space taken on is not given back here: the floor is now what it has.
        $this->getJson('/api/user/storage')->assertOk()->assertJsonPath('storage.min_gb', 105);
        // 105 sells nothing now, the clinic having just taken it on.
        foreach ([5, 55, 104.99, 105, 0, -1, 1006, 'lots', 50.555] as $bad) {
            $this->postJson('/api/user/storage', ['gb' => $bad])->assertUnprocessable();
        }
        $saved = $this->user->fresh();
        $this->assertSame([105 * $gb, 2], [(int) $saved->storage_limit, (int) $saved->paid_blocks]);

        // Upwards is fine, and the blocks follow.
        $this->takeOn(205)->assertJsonPath('storage.blocks', 4);

        // Room an administrator gave on top is kept when the clinic buys more.
        $this->user->refresh()->forceFill(['storage_limit' => 900 * $gb])->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->takeOn(255)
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
        $this->postJson('/api/user/storage', ['gb' => 150])->assertUnprocessable();
        // 400 GB is the five blocks it already has: nothing to sell, nothing to pay.
        $this->postJson('/api/user/storage', ['gb' => 400])->assertUnprocessable();
        $this->assertSame(5, (int) $this->user->fresh()->paid_blocks);

        // An administrator may charge it for more blocks than it could add itself;
        // it still can't undercut that rate by saving its own slider lower.
        $this->user->refresh()->forceFill(['paid_blocks' => 40])->save();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->getJson('/api/user/storage')->assertOk()
            ->assertJsonPath('storage.min_gb', 2150)   // Pro's 150 GB + the 40 blocks charged for
            ->assertJsonPath('storage.max_gb', 2150)   // and no room below it to drop to
            ->assertJsonPath('storage.blocks', 40);
        foreach ([400, 1150, 2149.99] as $under) {
            $this->postJson('/api/user/storage', ['gb' => $under])->assertUnprocessable();
        }
        $this->assertSame(40, (int) $this->user->fresh()->paid_blocks);
    }

    /** Take space on the only way there is: pick it, then pay for it. */
    private function takeOn(float $gb): TestResponse
    {
        $token = $this->postJson('/api/user/storage', ['gb' => $gb])->assertOk()->json('order.token');

        return $this->postJson("/api/user/orders/$token/pay")->assertOk();
    }

    /**
     * SMS are bought in packages, they add up, they never expire — and the
     * clinic is only ever told how many it has left, never how many it has
     * sent (that is for the administration pages).
     *
     * Buying one is not here: picking a package makes an order that has to be
     * paid for (Tests\Feature\Http\Controllers\Api\OrderControllerTest), and
     * what this route answers is only ever what the clinic now has.
     */
    public function test_the_clinic_is_told_only_what_it_has_left(): void
    {
        $sms = fn () => $this->getJson('/api/user/sms')->assertOk();
        $sms()->assertJsonPath('sms.left', 0)
            // The packages from plans.txt, in the order they are sold.
            ->assertJsonPath('sms.packages', [
                ['sms' => 100, 'price_eur' => 8],
                ['sms' => 500, 'price_eur' => 38],
                ['sms' => 1000, 'price_eur' => 72],
            ]);
        $this->assertSame(['left', 'packages'], array_keys($sms()->json('sms')));

        // Packages paid for add up, and what the row holds is what it was given.
        $this->buy(500);
        $this->buy(100);
        $this->assertSame(600, (int) $sms()->json('sms.left'));
        $this->assertSame([600, 0], [(int) $this->user->fresh()->sms_credits, (int) $this->user->fresh()->sms_used]);

        // Picking a package is not being given one: nothing is added until it is paid for.
        $this->postJson('/api/user/sms', ['sms' => 500])->assertOk();
        $this->assertSame(600, (int) $sms()->json('sms.left'));

        // Messages sent come off what it has left; what it sent stays ours to see.
        app(SmsService::class)->spend($this->user->id, 250);
        $this->assertSame(['left' => 350], array_intersect_key($sms()->json('sms'), ['left' => 0]));
        $this->assertSame(['left', 'packages'], array_keys($sms()->json('sms')));
    }

    /** Pick a package and pay for it, which is the only way SMS are ever bought. */
    private function buy(int $sms): void
    {
        $token = $this->postJson('/api/user/sms', ['sms' => $sms])->assertOk()->json('order.token');
        $this->postJson("/api/user/orders/$token/pay")->assertOk()
            ->assertJsonPath('message', 'Your SMS were added.');
    }

    /**
     * The plans the clinic may move to. Moving is a payment
     * (Tests\Feature\Http\Controllers\Api\OrderControllerTest); this route only
     * says what is on offer and what each one would cost this clinic — the
     * space its own files would need on a smaller plan included.
     */
    public function test_the_clinic_is_shown_the_three_plans_we_sell_and_what_each_costs_it(): void
    {
        $this->getJson('/api/user/plans')->assertOk()
            ->assertJsonCount(3, 'plans')
            // In the order they are offered, and the trial is not among them.
            ->assertJsonPath('plans.0.plan', 'basic')
            ->assertJsonPath('plans.0.current', true)   // a new account starts on Basic
            ->assertJsonPath('plans.0.gb', 5)
            ->assertJsonPath('plans.1.plan', 'clinic')
            ->assertJsonPath('plans.1.price_eur', 29)
            ->assertJsonPath('plans.1.monthly_eur', 29)  // nothing stored, so no extra space
            ->assertJsonPath('plans.1.blocks', 0)
            ->assertJsonPath('plans.1.too_small', false)
            ->assertJsonPath('plans.2.plan', 'pro')
            ->assertJsonPath('plans.2.gb', 150);

        // A block the clinic has bought is the floor of every card: space is
        // never given up here, so each plan carries it and its price.
        $this->takeOn(55);
        $this->getJson('/api/user/plans')->assertOk()
            ->assertJsonPath('plans.0.blocks', 1)
            ->assertJsonPath('plans.0.monthly_eur', 19)
            ->assertJsonPath('plans.2.monthly_eur', 53);
    }

    /**
     * The month's trial: one POST, nothing paid, and the day it ends told at
     * once. The card is offered only while the clinic may still take one.
     */
    public function test_the_clinic_starts_its_own_trial_once(): void
    {
        $this->getJson('/api/user/plans')->assertOk()
            ->assertJsonPath('trial.plan', 'trial')
            ->assertJsonPath('trial.price_eur', 0)
            ->assertJsonPath('trial.gb', 2);

        $answer = $this->postJson('/api/user/trial')->assertOk()->json();
        $ends = $answer['subscription']['ends_at'];
        $this->assertSame('Your trial has started. It ends on '.$ends.'.', $answer['message']);
        $this->assertSame('trial', (string) $this->user->fresh()->plan);
        $this->assertNotNull($this->user->fresh()->ends_at);

        // It is working, and the day is on the payload every page reads.
        $this->getJson('/api/dashboard')->assertOk();
        $this->getJson('/api/user', $this->stateful)->assertOk()
            ->assertJsonPath('user.plan', 'trial')
            ->assertJsonPath('user.ends_at', $ends)
            ->assertJsonPath('user.ended', false);

        // And it is gone from the card, and refused on the route.
        $this->getJson('/api/user/plans')->assertOk()->assertJsonPath('trial', null);
        $this->postJson('/api/user/trial')->assertUnprocessable();
        // Nothing was ordered for it either.
        $this->assertSame(0, DB::table('orders')->where('user_id', $this->user->id)->count());
    }

    /**
     * Leaving: one POST, nothing paid, and the clinic goes on working until the
     * day the period it paid for runs out.
     */
    public function test_the_clinic_ends_its_own_subscription_and_can_take_it_back(): void
    {
        $answer = $this->postJson('/api/user/cancel')->assertOk()
            ->assertJsonPath('subscription.ended', false)->json();
        $ends = $answer['subscription']['ends_at'];
        $this->assertSame('Your subscription will end on '.$ends.'.', $answer['message']);
        // 60 days of records after it, which is what the clinic is promised.
        $this->assertSame(60, SubscriptionService::GRACE_DAYS);
        $this->assertNotNull($answer['subscription']['keeps_until']);

        // It is still working, and the day is on the payload every page reads.
        $this->getJson('/api/user', $this->stateful)->assertOk()
            ->assertJsonPath('user.ends_at', $ends)
            ->assertJsonPath('user.ended', false);
        $this->getJson('/api/dashboard')->assertOk();
        // Nothing was ordered and nothing is to be paid for it.
        $this->assertSame(0, DB::table('orders')->where('user_id', $this->user->id)->count());

        // A second press has nothing left to end.
        $this->postJson('/api/user/cancel')->assertUnprocessable()
            ->assertJsonPath('errors.0', 'Your subscription is already ending on '.$ends.'.');

        // And it is taken back with one more.
        $this->deleteJson('/api/user/cancel')->assertOk()
            ->assertJsonPath('message', 'Your subscription goes on.')
            ->assertJsonPath('subscription.ends_at', null);
        $this->assertNull($this->user->fresh()->ends_at);
        $this->deleteJson('/api/user/cancel')->assertUnprocessable()
            ->assertJsonPath('errors.0', 'Your subscription is not ending.');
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

        // A package it pays for today counts in this period, at its own price.
        $this->buy(100);
        $this->assertSame([15.0, 0.0, 8.0, 23.0], $money($this->getJson('/api/user/bills')->assertOk()->json('data.0')));

        // And what it will be charged next month, beside them: Basic again from the
        // day this period ends, with the package of today left in the period it was
        // ordered in.
        $bills = $this->getJson('/api/user/bills')->assertOk();
        $this->assertSame($money($bills->json('next')), [15.0, 0.0, 0.0, 15.0]);
        $this->assertSame(date('Y-m-d', (int) strtotime($bills->json('data.0.to').' +1 day')), $bills->json('next.from'));
    }

    public function test_settings_need_a_login(): void
    {
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->putJson('/api/user/details', ['name' => 'X', 'email' => 'x@example.com'])->assertUnauthorized();
        $this->putJson('/api/user/practice', ['town' => 'Αθήνα'])->assertUnauthorized();
        $this->putJson('/api/user/password', [])->assertUnauthorized();
        $this->putJson('/api/user/locale', ['locale' => 'el'])->assertUnauthorized();
        $this->getJson('/api/user/storage')->assertUnauthorized();
        $this->postJson('/api/user/storage', ['gb' => 100])->assertUnauthorized();
        $this->getJson('/api/user/sms')->assertUnauthorized();
        $this->getJson('/api/user/bills')->assertUnauthorized();
        $this->postJson('/api/user/sms', ['sms' => 100])->assertUnauthorized();
        $this->getJson('/api/user/plans')->assertUnauthorized();
        $this->postJson('/api/user/plan', ['plan' => 'pro'])->assertUnauthorized();
    }
}
