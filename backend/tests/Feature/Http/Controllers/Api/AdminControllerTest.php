<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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
        $this->withoutMiddleware(ThrottleRequests::class);
        app()->setLocale('en');
        $this->seedClinic(); // vet@example.com: a clinic
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->is_admin = true;
        $this->admin->save();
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
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'trial'])->assertOk()->assertJsonPath('data.plan', 'trial');
        $this->actingAs($this->admin)->patchJson("/api/admin/accounts/{$this->user->id}", ['plan' => 'gold'])->assertUnprocessable();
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
}
