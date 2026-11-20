<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Services\ClinicUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Inviting a colleague into a clinic over the API: the owner's own five
 * routes, and the two public ones the invitation's mail opens — which carry
 * no login and no clinic, only the token.
 */
class ClinicUserControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const NO_TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    /** Requests from the app's own origin are "stateful" (session cookies), as the app's are. */
    private array $stateful = ['Referer' => 'http://localhost/'];

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->seedClinic();
    }

    /** The token out of the last message sent (.env.testing keeps them in an array). */
    private function tokenSent(): string
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages()->all();
        $this->assertNotEmpty($messages, 'nothing was sent');
        $sent = end($messages)->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $sent);
        preg_match('~/join/([0-9a-f]{64})~', (string) $sent->getHtmlBody(), $m);

        return $m[1] ?? '';
    }

    private function invite(string $email = 'nurse@example.com'): string
    {
        $this->api()->postJson('/api/user/people', ['email' => $email])->assertOk();

        return $this->tokenSent();
    }

    /**
     * The same, without signing anyone in first: a test that watches who the
     * accepting ends up signed in as can't have the owner left in the guard
     * by an earlier actingAs().
     */
    private function inviteDirect(string $email = 'nurse@example.com'): string
    {
        app(ClinicUserService::class)->invite($this->user, $email);

        return $this->tokenSent();
    }

    /* --------------------------------------------------------- the owner's own */

    public function test_the_owner_invites_an_address_and_sees_it_waiting(): void
    {
        $this->api()->postJson('/api/user/people', ['email' => 'Nurse@Example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'An invitation was sent to nurse@example.com.')
            ->assertJsonPath('invitations.0.email', 'nurse@example.com')
            // The owner is the first of the people, and is marked as such.
            ->assertJsonPath('people.0.is_owner', true)
            ->assertJsonCount(1, 'people');

        $this->assertNotSame('', $this->tokenSent());
    }

    public function test_an_address_already_in_use_is_refused(): void
    {
        $this->otherClinic('taken@example.com');

        $this->api()->postJson('/api/user/people', ['email' => 'taken@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Someone already uses that email address. Ask them for another one.');
    }

    public function test_the_owners_own_address_is_refused(): void
    {
        $this->api()->postJson('/api/user/people', ['email' => $this->user->email])->assertStatus(422);
    }

    public function test_something_that_is_not_an_address_is_refused(): void
    {
        $this->api()->postJson('/api/user/people', ['email' => 'not-an-address'])->assertStatus(422);
    }

    public function test_the_owner_takes_an_invitation_back_and_its_link_stops_working(): void
    {
        $token = $this->invite();
        $id = DB::table('clinic_invitations')->value('id');

        $this->api()->deleteJson("/api/user/invitations/$id")->assertOk()->assertJsonCount(0, 'invitations');
        $this->getJson("/api/invitation/$token")->assertNotFound();
    }

    public function test_sending_the_link_again_stops_the_one_before_it(): void
    {
        $first = $this->invite();
        $id = DB::table('clinic_invitations')->value('id');

        $this->api()->postJson("/api/user/invitations/$id/resend")->assertOk();
        $second = $this->tokenSent();

        $this->assertNotSame($first, $second);
        $this->getJson("/api/invitation/$first")->assertNotFound();
        $this->getJson("/api/invitation/$second")->assertOk();
    }

    public function test_the_owner_removes_a_colleague_who_is_signed_out_at_once(): void
    {
        $nurse = $this->subUser();
        DB::table('sessions')->insert(['id' => 'nurse-session', 'user_id' => $nurse->id,
            'payload' => '', 'last_activity' => time()]);

        $this->api()->deleteJson("/api/user/people/{$nurse->id}")->assertOk()->assertJsonCount(1, 'people');

        $this->assertNull(User::find($nurse->id));
        $this->assertSame(0, DB::table('sessions')->where('id', 'nurse-session')->count());
    }

    public function test_a_clinic_cannot_remove_another_clinics_person(): void
    {
        $other = $this->otherClinic();
        $theirs = $this->subUser($other, 'theirs@example.com');

        $this->api()->deleteJson("/api/user/people/{$theirs->id}")->assertNotFound();
        $this->assertNotNull(User::find($theirs->id));
    }

    public function test_the_owner_cannot_remove_themself_here(): void
    {
        $this->api()->deleteJson("/api/user/people/{$this->user->id}")->assertNotFound();
    }

    public function test_only_the_owner_may_manage_the_people(): void
    {
        $nurse = $this->subUser();

        $this->apiAs($nurse)->getJson('/api/user/people')->assertForbidden();
        $this->apiAs($nurse)->postJson('/api/user/people', ['email' => 'third@example.com'])->assertForbidden();
        $this->apiAs($nurse)->deleteJson('/api/user/people/1')->assertForbidden();
    }

    /* ------------------------------------------------------ a vet's card [441] */

    public function test_the_owner_invites_a_vet_from_their_card(): void
    {
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Δήμου', 'email' => 'eleni@example.com', 'status' => 'active']);

        $this->api()->getJson("/api/veterinarians/{$vet->veterinarian_id}/account")->assertOk()->assertJson(['state' => 'none']);
        // Whatever the body says, the address is the card's.
        $this->api()->postJson("/api/veterinarians/{$vet->veterinarian_id}/account/invite", ['email' => 'someone@else.com'])
            ->assertOk()->assertJson(['state' => 'invited', 'email' => 'eleni@example.com']);
        $this->assertSame(['eleni@example.com'], DB::table('clinic_invitations')->pluck('email')->all());

        $this->api()->postJson("/api/veterinarians/{$vet->veterinarian_id}/account/cancel")
            ->assertOk()->assertJson(['state' => 'none']);
        $this->assertSame(0, DB::table('clinic_invitations')->count());
    }

    /** The whole card is the holder's [442]: a colleague neither reads it nor uses it. */
    public function test_a_colleague_has_no_part_in_a_vets_card(): void
    {
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Δήμου', 'email' => 'nurse@example.com', 'status' => 'active']);
        $nurse = $this->subUser();
        $id = $vet->veterinarian_id;

        $this->apiAs($nurse)->getJson("/api/veterinarians/$id/account")->assertForbidden();
        $this->apiAs($nurse)->postJson("/api/veterinarians/$id/account/invite")->assertForbidden();
        $this->apiAs($nurse)->postJson("/api/veterinarians/$id/account/cancel")->assertForbidden();
        $this->apiAs($nurse)->postJson("/api/veterinarians/$id/account/link")->assertForbidden();
        $this->api()->getJson("/api/veterinarians/$id/account")->assertOk()->assertJson(['state' => 'member']);

        $this->api()->postJson("/api/veterinarians/$id/account/link")->assertOk()->assertJson(['state' => 'linked', 'is_owner' => false]);
        $this->assertSame($id, $nurse->fresh()->veterinarian_id);
    }

    /** A colleague is told one word of a vet [443][446]: an account, an invitation waiting, or neither. */
    public function test_a_colleague_is_told_whether_a_vet_has_an_account_or_is_invited(): void
    {
        $nurse = $this->subUser();
        $hers = $this->create('veterinarians', ['name' => 'Νοσηλεύτρια', 'email' => 'nurse@example.com', 'status' => 'active'])->veterinarian_id;
        $none = $this->create('veterinarians', ['name' => 'Κανείς', 'email' => 'nobody@example.com', 'status' => 'active'])->veterinarian_id;

        $this->apiAs($nurse)->getJson("/api/veterinarians/$hers/standing")->assertOk()->assertExactJson(['standing' => 'account']);
        $this->apiAs($nurse)->getJson("/api/veterinarians/$none/standing")->assertOk()->assertExactJson(['standing' => 'none']);

        // Invited and not answered: said as such, and nothing of when or to which address.
        $this->api()->postJson("/api/veterinarians/$none/account/invite")->assertOk();
        $this->apiAs($nurse)->getJson("/api/veterinarians/$none/standing")->assertOk()->assertExactJson(['standing' => 'invited']);
        // Run out, it is no invitation any more.
        DB::table('clinic_invitations')->update(['token_at' => now()->subDays(ClinicUserService::DAYS + 1)]);
        $this->apiAs($nurse)->getJson("/api/veterinarians/$none/standing")->assertOk()->assertExactJson(['standing' => 'none']);

        // A login switched off is no account to ask the vet through.
        $nurse->forceFill(['active' => false])->save();
        $this->api()->getJson("/api/veterinarians/$hers/standing")->assertOk()->assertExactJson(['standing' => 'none']);
        $this->apiAs($this->otherClinic())->getJson("/api/veterinarians/$hers/standing")->assertNotFound();
    }

    public function test_another_clinics_vet_card_is_not_found(): void
    {
        $this->api()->getJson('/api/veterinarians/V999/account')->assertNotFound();
        $this->api()->postJson('/api/veterinarians/V999/account/invite')->assertNotFound();
    }

    public function test_managing_the_people_needs_a_login(): void
    {
        $this->getJson('/api/user/people')->assertUnauthorized();
        $this->postJson('/api/user/people', ['email' => 'nurse@example.com'])->assertUnauthorized();
    }

    /* ------------------------------------------------------------ the public two */

    public function test_the_link_says_who_is_asking_without_a_login(): void
    {
        $token = $this->invite();

        $this->getJson("/api/invitation/$token")->assertOk()
            ->assertJsonPath('clinic', $this->user->name)
            ->assertJsonPath('email', 'nurse@example.com');

        // Reading it creates nobody.
        $this->assertNull(User::where('email', 'nurse@example.com')->first());
    }

    public function test_the_link_is_answered_once_and_makes_the_colleague(): void
    {
        $token = $this->inviteDirect();

        $this->postJson("/api/invitation/$token/accept", ['name' => 'Night Nurse',
            'password' => 'Trumpet-Harbour-71', 'password_confirmation' => 'Trumpet-Harbour-71'], $this->stateful)
            ->assertCreated()
            ->assertJsonPath('user.name', 'Night Nurse')
            ->assertJsonPath('user.is_owner', false)
            ->assertJsonPath('user.clinic', $this->user->name);

        $nurse = User::where('email', 'nurse@example.com')->first();
        $this->assertNotNull($nurse);
        $this->assertSame($this->user->id, $nurse->clinic_id);
        // Signed in on the spot: they have just chosen the password.
        $this->assertAuthenticatedAs($nurse);

        // A second press of the same link finds nothing left to spend.
        $this->postJson("/api/invitation/$token/accept", ['name' => 'Again',
            'password' => 'Trumpet-Harbour-71', 'password_confirmation' => 'Trumpet-Harbour-71'])->assertNotFound();
        $this->assertSame(1, User::where('email', 'nurse@example.com')->count());
    }

    public function test_the_new_colleague_takes_the_clinics_language(): void
    {
        $this->user->locale = 'el';
        $this->user->save();
        $token = $this->invite();

        $this->postJson("/api/invitation/$token/accept", ['name' => 'Νοσηλεύτρια',
            'password' => 'Trumpet-Harbour-71', 'password_confirmation' => 'Trumpet-Harbour-71'], $this->stateful)->assertCreated();

        $this->assertSame('el', User::where('email', 'nurse@example.com')->value('locale'));
    }

    public function test_a_weak_password_is_refused_and_makes_nobody(): void
    {
        $token = $this->invite();

        $this->postJson("/api/invitation/$token/accept", ['name' => 'Night Nurse',
            'password' => 'password', 'password_confirmation' => 'password'])->assertStatus(422);

        $this->assertNull(User::where('email', 'nurse@example.com')->first());
        // The link was not spent by a refused answer.
        $this->getJson("/api/invitation/$token")->assertOk();
    }

    /**
     * The name steers the password policy and is read before validation has
     * run, so anything that is not a string has to be nothing there rather
     * than a cast that warns its way into a 500 on a public route.
     */
    public function test_a_name_that_is_not_a_string_is_refused_not_a_server_error(): void
    {
        $token = $this->invite();

        $this->postJson("/api/invitation/$token/accept", ['name' => ['an array'],
            'password' => 'Trumpet-Harbour-71', 'password_confirmation' => 'Trumpet-Harbour-71'])->assertStatus(422);

        $this->assertNull(User::where('email', 'nurse@example.com')->first());
    }

    public function test_a_password_built_out_of_the_invited_address_is_refused(): void
    {
        $token = $this->invite();

        $this->postJson("/api/invitation/$token/accept", ['name' => 'Night Nurse',
            'password' => 'Nurse-Example-1', 'password_confirmation' => 'Nurse-Example-1'])->assertStatus(422);
    }

    public function test_an_unknown_token_is_not_found_and_a_malformed_one_is_not_a_route(): void
    {
        $this->getJson('/api/invitation/'.self::NO_TOKEN)->assertNotFound();
        $this->postJson('/api/invitation/'.self::NO_TOKEN.'/accept', [])->assertNotFound();

        $this->getJson('/api/invitation/nope')->assertNotFound();
        $this->postJson('/api/invitation/nope/accept', [])->assertNotFound();
    }

    public function test_a_link_older_than_a_week_is_gone(): void
    {
        $token = $this->invite();
        DB::table('clinic_invitations')->update(['token_at' => now()->subDays(8)->format('Y-m-d H:i:s')]);

        $this->getJson("/api/invitation/$token")->assertStatus(410);
        $this->postJson("/api/invitation/$token/accept", ['name' => 'Night Nurse',
            'password' => 'Trumpet-Harbour-71', 'password_confirmation' => 'Trumpet-Harbour-71'])->assertStatus(410);
    }

    public function test_a_closed_clinic_cannot_be_joined(): void
    {
        $token = $this->invite();
        $this->user->active = false;
        $this->user->save();

        $this->getJson("/api/invitation/$token")->assertForbidden();
    }

    public function test_an_address_taken_since_the_invitation_went_out_is_refused(): void
    {
        $token = $this->invite();
        $this->otherClinic('nurse@example.com');

        $this->postJson("/api/invitation/$token/accept", ['name' => 'Night Nurse',
            'password' => 'Trumpet-Harbour-71', 'password_confirmation' => 'Trumpet-Harbour-71'])->assertStatus(409);
    }
}
