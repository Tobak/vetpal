<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** The administration pages, the in-app messages and the landing page's contact form, over HTTP. */
class AdminControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic(); // vet@example.com: a clinic
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        // As App\Console\Commands\MakeAdmin leaves one: an administrator, on the trial.
        $this->admin->forceFill(['is_admin' => true, 'plan' => 'trial'])->save();
    }

    /** A question from the server, answered right (the answer read from its token, as only the server can). */
    private function answered(): array
    {
        $check = $this->getJson('/api/contact/check')->assertOk()->json();
        $this->assertMatchesRegularExpression('/^\d \+ \d$/', $check['question']);

        return ['check_token' => $check['token'], 'check_answer' => (string) json_decode(Crypt::decryptString($check['token']), true)['answer']];
    }

    public function test_the_contact_form_asks_a_question_answered_once_only(): void
    {
        $form = ['name' => 'Νέα', 'email' => 'nea@example.com', 'message' => 'Τιμές;'];
        $wrong = ['check_answer' => '99'] + $this->answered();
        $this->postJson('/api/contact', $form + $wrong)->assertUnprocessable()->assertJsonValidationErrors('check_answer');
        $this->postJson('/api/contact', $form + ['check_token' => 'made-up', 'check_answer' => '7'])->assertUnprocessable();
        $this->postJson('/api/contact', $form)->assertUnprocessable(); // no question at all

        $right = $this->answered();
        $this->postJson('/api/contact', $form + $right)->assertCreated();
        $this->postJson('/api/contact', $form + $right)->assertUnprocessable(); // the same token again
        $this->assertSame(1, DB::table('messages')->count());

        // A wrong email doesn't use the question up: fixed, the same answer goes through.
        $again = $this->answered();
        $this->postJson('/api/contact', ['email' => 'nope'] + $form + $again)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/contact', $form + $again)->assertCreated();
    }

    public function test_landing_contact_is_kept_and_bots_are_ignored(): void
    {
        $this->postJson('/api/contact', ['name' => 'Δρ. Νέα', 'email' => 'nea@example.com', 'phone' => '6900000000', 'message' => "Θα ήθελα demo.\nΕυχαριστώ"] + $this->answered())
            ->assertCreated();
        // The hidden "website" field filled in: a bot — told all went well, nothing kept.
        $this->postJson('/api/contact', ['name' => 'Bot', 'email' => 'bot@example.com', 'message' => 'spam', 'website' => 'http://spam'] + $this->answered())->assertCreated();
        $this->postJson('/api/contact', ['name' => 'X', 'email' => 'not-an-email', 'message' => 'x'] + $this->answered())->assertUnprocessable();
        // The phone is digits only, as the form itself keeps it.
        $this->postJson('/api/contact', ['name' => 'X', 'email' => 'x@example.com', 'message' => 'x', 'phone' => '+30 690 000 0000'] + $this->answered())
            ->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->assertSame([['landing', 'Δρ. Νέα', 'unread', null]],
            DB::table('messages')->get(['source', 'name', 'status', 'user_id'])->map(fn ($m) => array_values((array) $m))->all());
    }

    public function test_an_account_writes_from_the_app_and_sees_only_its_own_messages_and_answers(): void
    {
        $this->api()->postJson('/api/support', ['category' => 'problem', 'message' => 'Δεν ανοίγει η ακτινογραφία', 'page' => '/records/patients/P001', 'app_version' => '67',
            'name' => ' Δρ. Παπαδάκη ', 'phone' => '6900000001'],
            ['User-Agent' => 'Firefox'])->assertCreated();
        $this->api()->postJson('/api/support', ['category' => 'nonsense', 'message' => 'x'])->assertUnprocessable();
        $this->api()->postJson('/api/support', ['category' => 'idea', 'message' => '   '])->assertUnprocessable();
        $other = $this->otherClinic();
        $this->actingAs($other)->postJson('/api/support', ['category' => 'suggestion', 'message' => 'Theirs'])->assertCreated();

        $this->api()->getJson('/api/support')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.message', 'Δεν ανοίγει η ακτινογραφία')->assertJsonPath('data.0.status', 'unread');
        $this->assertDatabaseHas('messages', ['user_id' => $this->user->id, 'page' => '/records/patients/P001', 'app_version' => '67', 'user_agent' => 'Firefox',
            'name' => 'Δρ. Παπαδάκη', 'phone' => '6900000001']);
        // Both optional; a phone too long, or with anything but digits, is refused.
        $this->api()->postJson('/api/support', ['category' => 'question', 'message' => 'Χωρίς στοιχεία'])->assertCreated();
        $this->api()->postJson('/api/support', ['category' => 'question', 'message' => 'x', 'phone' => str_repeat('6', 31)])->assertUnprocessable();
        $this->api()->postJson('/api/support', ['category' => 'question', 'message' => 'x', 'phone' => '690-000-0001'])->assertUnprocessable();
    }

    public function test_only_administrators_reach_the_administration(): void
    {
        foreach (['/api/admin/accounts', '/api/admin/messages?source=app'] as $url) {
            $this->api()->getJson($url)->assertForbidden();
        }
        $this->api()->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'pro'])->assertForbidden();
        $this->assertSame('basic', $this->user->fresh()->plan);
        // Not through the profile either: plan, active, is_admin aren't the account's to set.
        $this->api()->putJson('/api/user/details', ['name' => 'X', 'email' => 'vet@example.com', 'is_admin' => true, 'plan' => 'pro'])->assertOk();
        $this->assertSame([false, 'basic'], [$this->user->fresh()->is_admin, $this->user->fresh()->plan]);
    }

    public function test_accounts_their_size_plan_and_deactivation(): void
    {
        $this->makePatient();
        $accounts = $this->actingAs($this->admin)->getJson('/api/admin/accounts')->assertOk()->json('data');
        $clinic = collect($accounts)->firstWhere('email', 'vet@example.com');
        $this->assertSame([1, 1, 'basic', true, false], [$clinic['owners'], $clinic['patients'], $clinic['plan'], $clinic['active'], $clinic['is_admin']]);

        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'clinic'])->assertOk()->assertJsonPath('data.plan', 'clinic');
        // Any paid plan, both ways; a trial is not one of them once it has changed
        // plan (test_a_trial_is_only_for_the_start_of_a_subscription).
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'pro'])->assertOk()->assertJsonPath('data.plan', 'pro');
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'gold'])->assertUnprocessable();
        // A clinic that is leaving shows the day, and an administrator can take
        // that ending back for one that asks us to — never set one.
        // A day still ahead: a fixed date turns into an ended account once it passes.
        $ends = now()->addMonth()->format('Y-m-d');
        $this->user->forceFill(['ends_at' => "$ends 00:00:00"])->save();
        $leaving = collect($this->actingAs($this->admin)->getJson('/api/admin/accounts')->json('data'))
            ->firstWhere('email', 'vet@example.com');
        $this->assertSame([$ends, false], [$leaving['ends_at'], $leaving['ended']]);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['ends_at' => now()->addMonths(2)->format('Y-m-d')])
            ->assertUnprocessable();
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['ends_at' => null])
            ->assertOk()->assertJsonPath('data.ends_at', null);
        $this->assertNull($this->user->fresh()->ends_at);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'pro'])->assertOk();
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->admin->id}", ['active' => false])->assertUnprocessable(); // not oneself

        // Deactivated: its sessions end, an open one is turned away, signing in is refused; its records stay.
        DB::table('sessions')->insert(['id' => 's1', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['active' => false])->assertOk()->assertJsonPath('data.active', false);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count());
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user->fresh())->getJson('/api/records/owners')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], ['Referer' => 'http://localhost/'])
            ->assertForbidden()->assertJsonPath('message', 'This account is deactivated. Contact us to activate it.');
        $this->assertSame(1, DB::table('patients')->where('user_id', $this->user->id)->count());
    }

    /**
     * The trial belongs to the start of a subscription: an account can be put on
     * one while it has never changed plan, and never again afterwards. An
     * administrator is on it permanently and is not moved off it at all.
     */
    public function test_a_trial_is_only_for_the_start_of_a_subscription(): void
    {
        $patch = fn (User $account, array $values) => $this->actingAs($this->admin)
            ->patchJson("/api/admin/accounts/{$account->id}", $values);
        $clinic = fn () => collect($this->actingAs($this->admin)->getJson('/api/admin/accounts')->assertOk()->json('data'))
            ->firstWhere('email', 'vet@example.com');

        // A new account has never changed plan, so the trial is still open to it.
        $this->assertTrue($clinic()['can_trial']);
        $patch($this->user, ['plan' => 'trial'])->assertOk()->assertJsonPath('data.plan', 'trial');
        // Having been given one, it has changed plan: that was its trial.
        $this->assertFalse($clinic()['can_trial']);

        // It subscribes, and from then on the trial is over for good.
        $patch($this->user, ['plan' => 'clinic'])->assertOk()->assertJsonPath('data.plan', 'clinic');
        $patch($this->user, ['plan' => 'trial'])->assertUnprocessable()
            ->assertJsonPath('message', 'A trial is only for the start of a subscription, and this account has already changed plan.');
        $patch($this->user, ['plan' => 'pro'])->assertOk(); // any paid plan still goes
        $patch($this->user, ['plan' => 'trial'])->assertUnprocessable();
        $this->assertSame('pro', $this->user->fresh()->plan);

        // An administrator is on the trial and is never moved off it.
        $this->assertSame('trial', $this->admin->fresh()->plan);
        $this->assertFalse(collect($this->actingAs($this->admin)->getJson('/api/admin/accounts')->json('data'))
            ->firstWhere('email', 'admin@example.com')['can_trial']);
        foreach (['basic', 'clinic', 'pro'] as $plan) {
            $patch($this->admin, ['plan' => $plan])->assertUnprocessable()
                ->assertJsonPath('message', 'An administrator stays on the trial plan.');
        }
        $patch($this->admin, ['plan' => 'trial'])->assertOk(); // where it already is
        $this->assertSame('trial', $this->admin->fresh()->plan);
    }

    /** What each clinic's files take, against what it may take, and giving one account more room. */
    public function test_the_space_an_account_uses_and_the_space_it_is_allowed(): void
    {
        $gb = 1024 * 1024 * 1024;
        $this->makePatient();
        DB::table('attachments')->insert(['user_id' => $this->user->id, 'patient_id' => 'P001', 'kind' => 'lab',
            'title' => 'Ούρα', 'original_name' => 'oura.pdf', 'mime' => 'application/pdf', 'size' => 3 * $gb,
            'sha256' => str_repeat('a', 64), 'path' => 'attachments/one.pdf', 'created_at' => now()]);

        $clinic = fn () => collect($this->actingAs($this->admin)->getJson('/api/admin/accounts')->assertOk()->json('data'))
            ->firstWhere('email', 'vet@example.com');
        // The sizes themselves are the panel's constants, read once by its shell
        // rather than ridden along with every page of accounts (GET /admin/bootstrap).
        $this->actingAs($this->admin)->getJson('/api/admin/bootstrap')->assertOk()
            ->assertJsonPath('plan_storage_gb.basic', 5)->assertJsonPath('plan_storage_gb.pro', 150);

        // On Basic, with no allowance of its own: the plan's 5 GB, 3 GB of them used.
        $this->assertSame([3 * $gb, 5 * $gb, false], [$clinic()['storage_bytes'], $clinic()['storage_limit'], $clinic()['storage_limit_own']]);

        // Given 400 GB of its own, which stays with it through a change of plan.
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => 400])
            ->assertOk()->assertJsonPath('data.storage_limit', 400 * $gb)->assertJsonPath('data.storage_limit_own', true);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'clinic'])
            ->assertOk()->assertJsonPath('data.storage_limit', 400 * $gb);

        // Emptied, it goes back to the plan's own space.
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => null])
            ->assertOk()->assertJsonPath('data.storage_limit', 50 * $gb)->assertJsonPath('data.storage_limit_own', false);

        // Part of a gigabyte, to two decimals.
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => 0.5])
            ->assertOk()->assertJsonPath('data.storage_limit', (int) ($gb / 2));
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => '2.25'])
            ->assertOk()->assertJsonPath('data.storage_limit', (int) (2.25 * $gb));

        // 0 is allowed: it keeps what it has and can upload nothing more.
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => 0])
            ->assertOk()->assertJsonPath('data.storage_limit', 0)->assertJsonPath('data.storage_limit_own', true);
        $this->assertSame(0, $this->user->fresh()->storage_limit);

        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => null])->assertOk();
        // What the account comes to a month: its plan, plus EUR 4 for each block it bought.
        // It is on Clinic by now, and has bought nothing.
        $this->assertSame([29, 0, 29], [$clinic()['plan_price_eur'], $clinic()['space_price_eur'], $clinic()['monthly_rate_eur']]);

        // An administrator giving it room is not a sale: the rate stays where it was.
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => 600])
            ->assertOk()->assertJsonPath('data.storage_limit', 600 * $gb)
            ->assertJsonPath('data.paid_blocks', 0)
            ->assertJsonPath('data.space_price_eur', 0)
            ->assertJsonPath('data.monthly_rate_eur', 29)
            ->assertJsonPath('data.plan_gb', 50)->assertJsonPath('data.bought_gb', 0);

        // Only the clinic choosing more space in its own settings is charged for it.
        $this->user->refresh()->forceFill(['paid_blocks' => 2])->save();
        $this->assertSame([8, 37, 100], [$clinic()['space_price_eur'], $clinic()['monthly_rate_eur'], $clinic()['bought_gb']]);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => 80])
            ->assertOk()->assertJsonPath('data.monthly_rate_eur', 37)   // untouched by the new allowance
            ->assertJsonPath('data.paid_blocks', 2);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => null])->assertOk();

        // The note kept about the account, which the clinic never sees.
        $this->assertNull($clinic()['notes']);
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['notes' => '  Ζήτησε 100 GB
Τιμολόγηση ετήσια  '])
            ->assertOk()->assertJsonPath('data.notes', 'Ζήτησε 100 GB
Τιμολόγηση ετήσια');
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['notes' => '   '])
            ->assertOk()->assertJsonPath('data.notes', null); // emptied
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['notes' => str_repeat('x', 2001)])
            ->assertUnprocessable();
        foreach ([-5, 'lots', 2.555, 10000.01, 10001] as $bad) {
            $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['storage_limit' => $bad])
                ->assertUnprocessable();
        }
        $this->assertNull($this->user->fresh()->storage_limit);
    }

    /** The space an account is charged for: what it adds to the rate, and the room that comes with it. */
    public function test_the_space_an_account_is_charged_for_sets_its_rate_and_its_room(): void
    {
        $gb = 1024 * 1024 * 1024;
        $patch = fn (array $values) => $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", $values);
        $clinic = fn () => collect($this->actingAs($this->admin)->getJson('/api/admin/accounts')->assertOk()->json('data'))
            ->firstWhere('email', 'vet@example.com');
        $this->actingAs($this->admin)->getJson('/api/admin/bootstrap')->assertOk()
            ->assertJsonPath('block_gb', 50)->assertJsonPath('block_price_eur', 4)->assertJsonPath('max_paid_blocks', 197);

        // Nothing bought yet: Basic's own 5 GB, at Basic's price.
        $this->assertSame([0, 0, 15], [$clinic()['paid_blocks'], $clinic()['space_price_eur'], $clinic()['monthly_rate_eur']]);

        // Charged for three blocks: EUR 12 of space on top, and the 155 GB it pays for to use.
        $patch(['paid_blocks' => 3])->assertOk()
            ->assertJsonPath('data.space_price_eur', 12)->assertJsonPath('data.monthly_rate_eur', 27)
            ->assertJsonPath('data.bought_gb', 150)
            ->assertJsonPath('data.storage_limit', 155 * $gb)->assertJsonPath('data.storage_limit_own', true);

        // An allowance already above what it pays for is left where it is.
        $patch(['storage_limit' => 900])->assertOk();
        $patch(['paid_blocks' => 4])->assertOk()
            ->assertJsonPath('data.monthly_rate_eur', 31)->assertJsonPath('data.storage_limit', 900 * $gb);

        // Charging for less takes no room away: that is done with the allowance.
        $patch(['paid_blocks' => 0])->assertOk()
            ->assertJsonPath('data.space_price_eur', 0)->assertJsonPath('data.monthly_rate_eur', 15)
            ->assertJsonPath('data.storage_limit', 900 * $gb);

        // A change of plan is priced with the blocks it is charged for.
        $patch(['plan' => 'pro', 'paid_blocks' => 2])->assertOk()
            ->assertJsonPath('data.plan_gb', 150)->assertJsonPath('data.monthly_rate_eur', 57);

        foreach ([-1, 2.5, 'two', null, 198] as $bad) {
            $patch(['paid_blocks' => $bad])->assertUnprocessable();
        }
        $this->assertSame(2, $this->user->fresh()->paid_blocks);
    }

    /**
     * The SMS an account was given and has sent. We see all three numbers, give
     * it more and take some back; the clinic never sees what it has sent, and
     * what it has sent is never rewritten.
     */
    public function test_the_sms_an_account_was_given_and_has_sent(): void
    {
        $patch = fn (array $values) => $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", $values);
        $clinic = fn () => collect($this->actingAs($this->admin)->getJson('/api/admin/accounts')->assertOk()->json('data'))
            ->firstWhere('email', 'vet@example.com');
        $this->actingAs($this->admin)->getJson('/api/admin/bootstrap')->assertOk()
            ->assertJsonPath('sms_packages.1', ['sms' => 500, 'price_eur' => 38])
            ->assertJsonPath('max_sms', 1000000);

        // Nothing given, nothing sent.
        $this->assertSame([0, 0, 0], [$clinic()['sms_credits'], $clinic()['sms_used'], $clinic()['sms_left']]);

        // A package given. SMS are paid for once, so the monthly rate doesn't move.
        $patch(['add_sms' => 500])->assertOk()
            ->assertJsonPath('data.sms_credits', 500)->assertJsonPath('data.sms_left', 500)
            ->assertJsonPath('data.monthly_rate_eur', 15);
        $patch(['add_sms' => 100])->assertOk()->assertJsonPath('data.sms_left', 600);

        // What it has sent is ours to see, and what it has left follows it.
        app(SmsService::class)->spend($this->user->id, 420);
        $this->assertSame([600, 420, 180], [$clinic()['sms_credits'], $clinic()['sms_used'], $clinic()['sms_left']]);

        // Taking some back stops at what it has already sent.
        $patch(['add_sms' => -1000])->assertOk()
            ->assertJsonPath('data.sms_credits', 420)->assertJsonPath('data.sms_used', 420)->assertJsonPath('data.sms_left', 0);

        // Not a total, and not nothing: anything that isn't a whole number to add is refused.
        foreach ([0, 2.5, 'some', null, 1000001, -1000001] as $bad) {
            $patch(['add_sms' => $bad])->assertUnprocessable();
        }
        $this->assertSame([420, 420], [(int) $this->user->fresh()->sms_credits, (int) $this->user->fresh()->sms_used]);

        // A clinic can't give itself any.
        $this->api()->patchJson("/api/admin/accounts/{$this->user->id}", ['add_sms' => 1000])->assertForbidden();
        $this->assertSame(420, (int) $this->user->fresh()->sms_credits);

        // Every change of them is a line in the account's log, newest first.
        $rows = $this->actingAs($this->admin)->getJson("/api/admin/accounts/{$this->user->id}/log")->assertOk()->json('data');
        $this->assertSame(['sms', 'sms', 'sms'], array_column($rows, 'kind'));
        $this->assertSame([['600', '420'], ['500', '600'], ['0', '500']], array_map(fn ($r) => [$r['from'], $r['to']], $rows));
        $this->assertSame([15, 15, 15], array_column($rows, 'monthly_rate_eur'));
        $this->assertSame([false, false, false], array_column($rows, 'by_self'));
        $this->assertSame($this->admin->name, $rows[0]['by']);
    }

    /**
     * The charging periods an administrator reads for one account: the same
     * figures the clinic sees in its own settings (the sums themselves are
     * Tests\Feature\Services\BillingServiceTest).
     */
    public function test_an_administrator_reads_an_accounts_periods(): void
    {
        // Something to bill: Clinic, with two blocks of space sold to it.
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}",
            ['plan' => 'clinic', 'paid_blocks' => 2])->assertOk();

        $bills = $this->actingAs($this->admin)->getJson("/api/admin/accounts/{$this->user->id}/bills")->assertOk()->json('data');
        $this->assertNotEmpty($bills);
        // The period that is running comes first, from the day it entered Clinic.
        $this->assertSame(date('Y-m-d'), $bills[0]['from']);
        $this->assertTrue($bills[0]['estimate']);
        $this->assertSame('clinic', $bills[0]['plan']);
        // The parts add up to the total, and there is something to pay.
        $month = $bills[0];
        $this->assertSame((float) $month['total_eur'],
            round((float) $month['plan_eur'] + (float) $month['space_eur'] + (float) $month['sms_eur'], 2));
        $this->assertGreaterThan(0, (float) $month['total_eur']);

        // The month after it, which the clinic is shown as well: the plan whole
        // again, and the two blocks for a whole month of their own.
        $next = $this->actingAs($this->admin)->getJson("/api/admin/accounts/{$this->user->id}/bills")->assertOk()->json('next');
        $this->assertSame([$month['plan_eur'], 8.0], [$next['plan_eur'], (float) $next['space_eur']]);
        $this->assertSame(date('Y-m-d', (int) strtotime($month['to'].' +1 day')), $next['from']);

        // Administrators only, and only an account we have.
        $this->api()->getJson("/api/admin/accounts/{$this->user->id}/bills")->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/admin/accounts/99999/bills')->assertNotFound();
    }

    /**
     * Every row of the list says the last day of the period running now — the
     * same day the account's own bills end it on — and nothing for an account
     * that has no period: ours, or one whose subscription has ended.
     */
    public function test_each_account_says_when_its_running_period_ends(): void
    {
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'clinic'])->assertOk();
        $gone = $this->otherClinic('gone@example.com');
        $gone->forceFill(['ends_at' => now()->subDay()])->save();

        $rows = collect($this->actingAs($this->admin)->getJson('/api/admin/accounts?limit=100')->assertOk()->json('data'))
            ->keyBy('email');
        $bills = $this->actingAs($this->admin)->getJson("/api/admin/accounts/{$this->user->id}/bills")->json('data');

        $this->assertSame($bills[0]['to'], $rows['vet@example.com']['period_until']);
        $this->assertGreaterThanOrEqual(date('Y-m-d'), $rows['vet@example.com']['period_until']);
        $this->assertNull($rows['admin@example.com']['period_until']);
        $this->assertNull($rows['gone@example.com']['period_until']);
        // The account's own page reads the same row.
        $this->actingAs($this->admin)->getJson("/api/admin/accounts/{$this->user->id}")->assertOk()
            ->assertJsonPath('data.period_until', $bills[0]['to']);
    }

    /** The log an administrator reads per account: plan and space changes, newest first. */
    public function test_the_account_log_keeps_every_plan_and_space_change(): void
    {
        $gb = 1024 * 1024 * 1024;
        $patch = fn (array $values) => $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", $values);
        /** @return array<int, array<string, mixed>> */
        $log = fn (): array => $this->actingAs($this->admin)->getJson("/api/admin/accounts/{$this->user->id}/log")->assertOk()->json('data');

        $this->assertCount(0, $log()); // nothing has happened to it yet

        // An administrator moves it to Clinic and sells it two blocks.
        $patch(['plan' => 'clinic'])->assertOk();
        $patch(['paid_blocks' => 2])->assertOk();
        // And gives it room it is not charged for.
        $patch(['storage_limit' => 400])->assertOk();

        $rows = $log();
        $this->assertCount(3, $rows);
        // Newest first: the allowance, the sale, the plan.
        $this->assertSame(['allowance', 'space', 'plan'], array_column($rows, 'kind'));
        $this->assertSame(['150', '0', 'basic'], array_column($rows, 'from'));
        $this->assertSame(['400', '2', 'clinic'], array_column($rows, 'to'));
        // The rate each change left behind: Clinic alone, then its two blocks, which the allowance doesn't touch.
        $this->assertSame([37, 37, 29], array_column($rows, 'monthly_rate_eur'));
        // Every one of them by the administrator, not the clinic.
        $by = $this->admin->name;
        $this->assertSame([$by, $by, $by], array_map(fn ($r) => $r['by'], $rows));
        $this->assertSame([false, false, false], array_column($rows, 'by_self'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', $rows[0]['at']);

        // A change that changes nothing is not a line: the plan is already Clinic.
        $patch(['plan' => 'clinic'])->assertOk();
        $patch(['notes' => 'Τιμολόγηση ετήσια'])->assertOk();
        $this->assertCount(3, $log());

        // The clinic buying space itself is logged as its own doing.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], ['Referer' => 'http://localhost/'])->assertOk();
        $token = $this->postJson('/api/user/storage', ['gb' => 250], ['Referer' => 'http://localhost/'])
            ->assertOk()->json('order.token');
        $this->postJson("/api/user/orders/$token/pay", [], ['Referer' => 'http://localhost/'])->assertOk();
        $this->app['auth']->forgetGuards();

        $rows = $log();
        $this->assertCount(4, $rows);
        $this->assertSame(['space', '2', '4', true], [$rows[0]['kind'], $rows[0]['from'], $rows[0]['to'], $rows[0]['by_self']]);
        $this->assertSame(45, $rows[0]['monthly_rate_eur']); // Clinic's 29 + four blocks
        $this->assertSame(400 * $gb, $this->user->fresh()->storage_limit); // the room it was given stays

        // Only administrators read it.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user->fresh())->getJson("/api/admin/accounts/{$this->user->id}/log")->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/admin/accounts/99999/log')->assertNotFound();
    }

    public function test_messages_by_source_and_status_marked_and_answered(): void
    {
        $this->api()->postJson('/api/support', ['category' => 'question', 'message' => 'Πώς βάζω DICOM;'])->assertCreated();
        $this->postJson('/api/contact', ['name' => 'Νέα', 'email' => 'nea@example.com', 'message' => 'Τιμές;'] + $this->answered())->assertCreated();
        $admin = fn () => $this->actingAs($this->admin);

        $app = $admin()->getJson('/api/admin/messages?source=app')->assertOk()
            ->assertJsonPath('counts.unread', 1)->assertJsonPath('unread.app', 1)->assertJsonPath('unread.landing', 1)
            ->assertJsonPath('data.0.account_email', 'vet@example.com')->json('data.0');
        $admin()->getJson('/api/admin/messages?source=landing&status=read')->assertOk()->assertJsonCount(0, 'data');
        $admin()->getJson('/api/admin/messages?source=other')->assertUnprocessable();

        $admin()->patchJson("/api/admin/messages/{$app['id']}", ['status' => 'read'])->assertOk()->assertJsonPath('data.status', 'read');
        $admin()->patchJson("/api/admin/messages/{$app['id']}", ['status' => 'unread'])->assertOk()->assertJsonPath('data.status', 'unread');
        $admin()->patchJson("/api/admin/messages/{$app['id']}", ['status' => 'maybe'])->assertUnprocessable();
        // An answer marks it answered, and the account reads it in the app.
        $admin()->patchJson("/api/admin/messages/{$app['id']}", ['reply' => 'Από τα Αρχεία του ασθενή.'])->assertOk()->assertJsonPath('data.status', 'answered');
        $this->api()->getJson('/api/support')->assertJsonPath('data.0.status', 'answered')->assertJsonPath('data.0.reply', 'Από τα Αρχεία του ασθενή.');
        $admin()->patchJson('/api/admin/messages/999999', ['status' => 'read'])->assertNotFound();
    }

    public function test_a_new_account_is_active_on_basic_and_not_an_administrator(): void
    {
        // Accounts are no longer made over HTTP (public sign-up is closed), so this
        // makes one the way the app's own code does and checks what it comes with.
        $new = $this->otherClinic('new@example.com');

        $this->assertSame('basic', $new->plan ?? 'basic');
        $this->assertFalse((bool) $new->is_admin);
        // It can use the app, in a clinic of its own: no records, the standard species.
        $this->actingAs($new, 'sanctum')->getJson('/api/records/owners')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($new, 'sanctum')->getJson('/api/admin/accounts')->assertForbidden();
    }

    /**
     * Whether emails and SMS go out, and to whom [354]: the administrator's to
     * change, read back in the panel's bootstrap, and nobody else's.
     */
    public function test_the_delivery_switches_are_the_administrators(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net', 'sms.to.number' => null]);
        $admin = fn () => $this->actingAs($this->admin, 'sanctum');

        $admin()->getJson('/api/admin/bootstrap')->assertOk()
            ->assertJsonPath('delivery.email.to', 'test')->assertJsonPath('delivery.email.chosen', false)
            ->assertJsonPath('delivery.sms.to', 'real');

        $admin()->patchJson('/api/admin/delivery', ['channel' => 'email', 'to' => 'real'])->assertOk()
            ->assertJsonPath('delivery.email.to', 'real')->assertJsonPath('delivery.email.chosen', true);
        $admin()->patchJson('/api/admin/delivery', ['channel' => 'sms', 'on' => false])->assertOk()
            ->assertJsonPath('delivery.sms.on', false)->assertJsonPath('delivery.sms.blocked', true);
        // «test» for SMS with no test number in .env: chosen, and nothing will leave.
        $admin()->patchJson('/api/admin/delivery', ['channel' => 'sms', 'on' => true, 'to' => 'test'])->assertOk()
            ->assertJsonPath('delivery.sms.to', 'test')->assertJsonPath('delivery.sms.blocked', true);

        $admin()->patchJson('/api/admin/delivery', ['channel' => 'fax', 'on' => true])->assertUnprocessable();
        $admin()->patchJson('/api/admin/delivery', ['channel' => 'email', 'to' => 'everyone'])->assertUnprocessable();
        // A clinic may not touch it.
        $this->api()->patchJson('/api/admin/delivery', ['channel' => 'email', 'on' => false])->assertForbidden();
    }

    /** The provider's balance, asked live for the panel's counter, and an administrator's alone. */
    public function test_the_sms_providers_balance_is_the_administrators(): void
    {
        // One fake for the whole test: a later Http::fake() is only asked after it.
        Http::fake(['sms1.greeksms.gr/credits/index.php' => Http::response('1250.5')]);

        // As .env.testing leaves it: no provider, so nothing to ask.
        $this->actingAs($this->admin)->getJson('/api/admin/sms-credits')->assertOk()
            ->assertExactJson(['configured' => false, 'credits' => null]);
        Http::assertNothingSent();

        config(['sms.url' => 'https://sms1.greeksms.gr/', 'sms.username' => 'waters', 'sms.password' => 'secret']);
        $this->actingAs($this->admin)->getJson('/api/admin/sms-credits')->assertOk()
            ->assertExactJson(['configured' => true, 'credits' => 1250.5]);

        $this->api()->getJson('/api/admin/sms-credits')->assertForbidden();
    }
}
