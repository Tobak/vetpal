<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Services\RecordService;
use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * A colleague invited into a clinic works in **that clinic's** records —
 * the whole point of App\Http\Middleware\UseTenant handing the tenant
 * clinicId() rather than the signed-in id.
 *
 * This is the load-bearing test of the feature. Alpha's records all say
 * "Alpha" and Beta's "Beta", so a leak either way shows up as the wrong
 * word; Alpha's colleague must see every "Alpha" and no "Beta" at all.
 */
class ClinicSubUserAccessTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $alpha;

    private User $beta;

    private User $nurse;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->alpha = $this->user;
        $this->beta = $this->otherClinic('beta@example.com');
        Tenant::set(null);
        $this->clinic($this->alpha, 'Alpha');
        $this->clinic($this->beta, 'Beta');
        // Alpha's colleague: a login of their own, working in Alpha's clinic.
        $this->nurse = $this->subUser($this->alpha);
    }

    /** One owner and one pet per clinic, both numbered O001 / P001. */
    private function clinic(User $user, string $name): void
    {
        Tenant::act($user->id, function () use ($name) {
            $records = app(RecordService::class);
            $records->create('owners', ['name' => "$name Owner", 'phone' => '6900000001']);
            $records->create('patients', ['owner_id' => 'O001', 'name' => "$name Pet", 'species_id' => 'S001']);
        });
    }

    public function test_a_colleague_reads_the_clinics_records_and_not_another_clinics(): void
    {
        $patients = $this->apiAs($this->nurse)->getJson('/api/records/patients?limit=100')->assertOk();
        $this->assertStringContainsString('Alpha Pet', $patients->getContent());
        $this->assertStringNotContainsString('Beta', $patients->getContent());

        // The same code is a different record in each clinic; the colleague gets Alpha's.
        $this->apiAs($this->nurse)->getJson('/api/records/patients/P001')->assertOk()
            ->assertJsonPath('data.name', 'Alpha Pet');
    }

    public function test_every_table_a_colleague_lists_is_the_clinics_own(): void
    {
        foreach (array_keys(Registry::TABLES) as $table) {
            $list = $this->apiAs($this->nurse)->getJson("/api/records/$table?limit=100")->assertOk();
            $this->assertStringNotContainsString('Beta', $list->getContent(), "list of $table");
        }
    }

    public function test_what_a_colleague_writes_belongs_to_the_clinic_not_to_them(): void
    {
        $this->apiAs($this->nurse)->postJson('/api/records/owners', ['name' => 'Alpha Third'])->assertCreated();

        // The row is the clinic's: the owner sees it, and it carries the clinic's user_id.
        $this->assertStringContainsString('Alpha Third',
            $this->api()->getJson('/api/records/owners?limit=100')->assertOk()->getContent());
        $this->assertSame($this->alpha->id,
            (int) Tenant::act($this->alpha->id, fn () => Tenant::table('owners')->where('name', 'Alpha Third')->value('user_id')));
    }

    public function test_a_colleague_may_do_the_clinics_work_but_not_spend_its_money(): void
    {
        // Theirs to do.
        $this->apiAs($this->nurse)->getJson('/api/dashboard')->assertOk();
        $this->apiAs($this->nurse)->getJson('/api/user/storage')->assertOk();
        $this->apiAs($this->nurse)->getJson('/api/user/sms')->assertOk();

        // The account holder's alone.
        // Buying a package or more space, and every step of paying for either: a
        // colleague can't start a payment, and can't finish one the owner started.
        $token = str_repeat('a', 64);
        $this->apiAs($this->nurse)->postJson('/api/user/storage', ['gb' => 100])->assertForbidden();
        $this->apiAs($this->nurse)->postJson('/api/user/sms', ['sms' => 100])->assertForbidden();
        // The plan above all: it is the clinic's subscription, and reading what
        // the plans cost is as much the owner's as moving between them.
        $this->apiAs($this->nurse)->getJson('/api/user/plans')->assertForbidden();
        $this->apiAs($this->nurse)->postJson('/api/user/plan', ['plan' => 'pro'])->assertForbidden();
        $this->apiAs($this->nurse)->getJson("/api/user/orders/$token")->assertForbidden();
        $this->apiAs($this->nurse)->postJson("/api/user/orders/$token/pay")->assertForbidden();
        $this->apiAs($this->nurse)->deleteJson("/api/user/orders/$token")->assertForbidden();
        $this->apiAs($this->nurse)->getJson('/api/user/bills')->assertForbidden();
        $this->apiAs($this->nurse)->getJson('/api/user/people')->assertForbidden();
        $this->apiAs($this->nurse)->postJson('/api/user/people', ['email' => 'third@example.com'])->assertForbidden();
    }

    public function test_a_colleague_changes_their_own_name_and_password_not_the_clinics(): void
    {
        $this->apiAs($this->nurse)->putJson('/api/user/details', ['name' => 'Night Nurse'])->assertOk();

        $this->assertSame('Night Nurse', $this->nurse->refresh()->name);
        $this->assertNotSame('Night Nurse', $this->alpha->refresh()->name);
    }

    public function test_the_app_is_told_whose_clinic_it_is_and_that_they_do_not_own_it(): void
    {
        // From the app's own origin, so the request has a session: /api/user also
        // reads the impersonation banner out of it.
        $stateful = ['Referer' => 'http://localhost/'];
        $this->actingAs($this->nurse)->getJson('/api/user', $stateful)->assertOk()
            ->assertJsonPath('user.is_owner', false)
            ->assertJsonPath('user.clinic', $this->alpha->name)
            // The plan shown is the clinic's, the colleague's row having none of its own.
            ->assertJsonPath('user.plan', $this->alpha->plan);
    }

    public function test_the_account_holder_is_told_they_own_the_clinic(): void
    {
        $this->actingAs($this->alpha)->getJson('/api/user', ['Referer' => 'http://localhost/'])->assertOk()
            ->assertJsonPath('user.is_owner', true)
            ->assertJsonPath('user.clinic', $this->alpha->name);
    }

    public function test_closing_a_clinic_turns_its_colleagues_away_too(): void
    {
        $this->alpha->active = false;
        $this->alpha->save();
        $this->app['auth']->forgetGuards();

        $this->apiAs($this->nurse)->getJson('/api/records/patients')->assertForbidden();
    }

    /**
     * Turned away at the login screen, not signed in to a session that every
     * later request would refuse: App\Services\AuthService asks the clinic as
     * App\Http\Middleware\EnsureActiveAccount does.
     */
    public function test_a_colleague_of_a_closed_clinic_cannot_even_sign_in(): void
    {
        $this->alpha->active = false;
        $this->alpha->save();

        $this->postJson('/api/login', ['email' => $this->nurse->email, 'password' => 'secret-pass'],
            ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->assertGuest();
    }

    public function test_a_colleague_of_an_open_clinic_signs_in_as_usual(): void
    {
        $this->postJson('/api/login', ['email' => $this->nurse->email, 'password' => 'secret-pass'],
            ['Referer' => 'http://localhost/'])->assertOk()->assertJsonPath('user.is_owner', false);
    }

    /**
     * Accounts are clinics. A colleague has no plan, space or SMS of their own
     * and is not in the accounts listing, so changing one is not found rather
     * than written and answered with nothing.
     */
    public function test_a_colleague_is_not_an_account_an_administrator_can_change(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->forceFill(['is_admin' => true, 'plan' => 'trial'])->save();
        $was = (string) $this->nurse->plan;

        $this->apiAs($admin)->patchJson("/api/admin/accounts/{$this->nurse->id}", ['plan' => 'pro'])
            ->assertNotFound();

        $this->assertSame($was, (string) $this->nurse->refresh()->plan);
    }

    public function test_a_colleague_of_one_clinic_is_nobody_in_another(): void
    {
        // Beta's records are reached through Beta's own login and no other.
        $this->assertStringNotContainsString('Beta',
            $this->apiAs($this->nurse)->getJson('/api/records/owners?limit=100')->assertOk()->getContent());
        $this->assertStringContainsString('Beta',
            $this->apiAs($this->beta)->getJson('/api/records/owners?limit=100')->assertOk()->getContent());
    }
}
