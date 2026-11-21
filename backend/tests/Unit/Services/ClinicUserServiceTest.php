<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Mail\ClinicInvitation;
use App\Models\User;
use App\Repositories\ClinicInvitationRepository;
use App\Repositories\UserRepository;
use App\Repositories\VetAccountRepository;
use App\Services\AuthService;
use App\Services\ChatService;
use App\Services\ClinicUserService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Who may be invited, what a link is worth and what it is refused for: the
 * rules on their own, with the rows mocked.
 */
class ClinicUserServiceTest extends TestCase
{
    /** A token of the right shape, so the service looks it up at all. */
    private const TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    /** @var MockInterface&ClinicInvitationRepository */
    private MockInterface $invitations;

    /** @var MockInterface&UserRepository */
    private MockInterface $users;

    /** @var MockInterface&ChatService */
    private MockInterface $chat;

    /** @var MockInterface&VetAccountRepository */
    private MockInterface $vets;

    private ClinicUserService $service;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app()->setLocale('en');
        config(['mail.locale' => null, 'mail.test_to.address' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->invitations = Mockery::mock(ClinicInvitationRepository::class);
        $this->users = Mockery::mock(UserRepository::class);
        // The conversation's own service, which an accepted invitation stamps a
        // new colleague's reading with [327] — a real one, over a mocked
        // repository, so the stamping is seen to happen and touches no database.
        $this->chat = Mockery::mock(ChatService::class);
        $this->chat->shouldReceive('startWhereItIs')->byDefault();
        $this->vets = Mockery::mock(VetAccountRepository::class);
        $this->service = new ClinicUserService($this->invitations, $this->users, app(AuthService::class), $this->chat, $this->vets);

        $this->owner = new User(['name' => 'Κτηνιατρείο Αθηνών', 'email' => 'clinic@example.com', 'locale' => 'el']);
        $this->owner->id = 7;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An invitation as the rules read it, with its clinic alongside. */
    private function invitation(array $row = []): object
    {
        return (object) array_merge([
            'id' => 1, 'user_id' => 7, 'email' => 'nurse@example.com',
            'token_at' => now()->format('Y-m-d H:i:s'),
            'clinic' => 'Κτηνιατρείο Αθηνών', 'clinic_email' => 'clinic@example.com',
            'clinic_locale' => 'el', 'clinic_active' => 1,
        ], $row);
    }

    /* ------------------------------------------------------------- inviting */

    public function test_an_invitation_is_sent_and_only_its_hash_is_kept(): void
    {
        $this->users->shouldReceive('existsByEmail')->with('nurse@example.com')->andReturn(false);
        $kept = null;
        $this->invitations->shouldReceive('remember')->once()
            ->with(7, 'nurse@example.com', Mockery::capture($kept), Mockery::any(), null);

        $sent = $this->service->invite($this->owner, 'nurse@example.com');

        $this->assertSame('nurse@example.com', $sent['email']);
        Mail::assertSent(ClinicInvitation::class);
        // What is kept is a sha256, never a token anybody could use.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $kept);
        $this->assertStringNotContainsString((string) $kept, $this->linkSent());
    }

    /** The link in the message, as the person would open it. */
    private function linkSent(): string
    {
        $link = '';
        Mail::assertSent(ClinicInvitation::class, function (ClinicInvitation $mail) use (&$link) {
            $link = $mail->link;

            return true;
        });

        return $link;
    }

    public function test_the_link_points_at_the_apps_join_page(): void
    {
        $this->users->shouldReceive('existsByEmail')->andReturn(false);
        $this->invitations->shouldReceive('remember')->once();

        $this->service->invite($this->owner, 'nurse@example.com');

        $this->assertMatchesRegularExpression('~^https://vetpal\.net/join/[0-9a-f]{64}$~', $this->linkSent());
    }

    public function test_an_address_already_in_use_is_refused_and_nothing_is_written(): void
    {
        $this->users->shouldReceive('existsByEmail')->with('nurse@example.com')->andReturn(true);
        $this->invitations->shouldReceive('remember')->never();

        $this->expectException(RecordException::class);
        try {
            $this->service->invite($this->owner, 'nurse@example.com');
        } finally {
            Mail::assertNothingSent();
        }
    }

    public function test_the_owners_own_address_is_refused_before_anything_is_looked_up(): void
    {
        $this->users->shouldReceive('existsByEmail')->never();

        $this->expectException(RecordException::class);
        $this->service->invite($this->owner, 'CLINIC@example.com');
    }

    public function test_an_address_is_lowercased_and_trimmed_before_it_is_used(): void
    {
        $this->users->shouldReceive('existsByEmail')->with('nurse@example.com')->andReturn(false);
        $this->invitations->shouldReceive('remember')->once()->with(7, 'nurse@example.com', Mockery::any(), Mockery::any(), null);

        $this->assertSame('nurse@example.com', $this->service->invite($this->owner, '  Nurse@Example.COM ')['email']);
    }

    public function test_something_that_is_not_an_address_is_refused(): void
    {
        $this->users->shouldReceive('existsByEmail')->never();

        foreach (['', 'not-an-address', 'a@b@c', 12345] as $bad) {
            try {
                $this->service->invite($this->owner, $bad);
                $this->fail('accepted '.var_export($bad, true));
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    /** A message the mail server refused leaves no link behind that was never sent. */
    public function test_a_refused_message_keeps_no_link(): void
    {
        $this->users->shouldReceive('existsByEmail')->andReturn(false);
        $this->invitations->shouldReceive('remember')->never();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $this->expectException(RecordException::class);
        $this->service->invite($this->owner, 'nurse@example.com');
    }

    /* -------------------------------------------------------------- the link */

    public function test_a_link_says_which_clinic_is_asking(): void
    {
        $this->invitations->shouldReceive('byToken')->once()
            ->with(hash('sha256', self::TOKEN))->andReturn($this->invitation());

        $this->assertSame(['clinic' => 'Κτηνιατρείο Αθηνών', 'email' => 'nurse@example.com', 'name' => ''],
            $this->service->look(self::TOKEN));
    }

    /** Sent from a vet's card [441], the link also says whom: the join page fills the name in. */
    public function test_a_link_from_a_vets_card_names_the_vet(): void
    {
        $this->invitations->shouldReceive('byToken')->andReturn($this->invitation(['veterinarian_id' => 'V001']));
        $this->vets->shouldReceive('vet')->once()->with('V001')
            ->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη Δήμου', 'email' => 'nurse@example.com']);

        $this->assertSame('Ελένη Δήμου', $this->service->look(self::TOKEN)['name']);
    }

    /* ---------------------------------------------------------- a vet's card */

    /** The address is the card's, never the request's — and the invitation remembers the vet. */
    public function test_a_vet_is_invited_at_the_address_on_their_card(): void
    {
        $this->vets->shouldReceive('vet')->with('V001')
            ->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη Δήμου', 'email' => ' Eleni@Example.com ']);
        $this->users->shouldReceive('byVet')->with(7, 'V001')->andReturn(null);
        $this->users->shouldReceive('memberByEmail')->with(7, 'eleni@example.com')->andReturn(null);
        $this->users->shouldReceive('existsByEmail')->with('eleni@example.com')->andReturn(false);
        $this->invitations->shouldReceive('remember')->once()
            ->with(7, 'eleni@example.com', Mockery::any(), Mockery::any(), 'V001');

        $this->assertSame('eleni@example.com', $this->service->inviteVet($this->owner, 'V001')['email']);
        Mail::assertSent(ClinicInvitation::class, fn ($m) => $m->hasTo('eleni@example.com'));
    }

    public function test_a_vet_with_no_address_is_not_invited(): void
    {
        $this->vets->shouldReceive('vet')->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη', 'email' => null]);
        $this->users->shouldReceive('byVet')->andReturn(null);
        $this->invitations->shouldReceive('remember')->never();

        $this->expectException(RecordException::class);
        $this->service->inviteVet($this->owner, 'V001');
    }

    /** Someone already signing in here with the card's address is linked, never invited a second time. */
    public function test_a_vet_already_signing_in_here_is_not_invited(): void
    {
        $this->vets->shouldReceive('vet')->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη', 'email' => 'eleni@example.com']);
        $this->users->shouldReceive('byVet')->andReturn(null);
        $this->users->shouldReceive('memberByEmail')->andReturn(new User(['name' => 'Ελένη']));
        $this->invitations->shouldReceive('remember')->never();

        $this->expectException(RecordException::class);
        $this->service->inviteVet($this->owner, 'V001');
    }

    public function test_another_clinics_vet_is_not_found(): void
    {
        $this->vets->shouldReceive('vet')->with('V999')->andReturn(null);

        try {
            $this->service->vetAccount(7, 'V999');
            $this->fail('A vet that is not the clinic\'s was read.');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    /** Taken back from the vet's card [442]: the invitation waiting on the card's address, this clinic's. */
    public function test_the_invitation_on_a_vets_card_is_taken_back(): void
    {
        $this->vets->shouldReceive('vet')->with('V001')
            ->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη', 'email' => 'Eleni@Example.com']);
        $this->invitations->shouldReceive('pendingFor')->once()->with(7, 'eleni@example.com')
            ->andReturn((object) ['id' => 3, 'email' => 'eleni@example.com', 'veterinarian_id' => 'V001', 'token_at' => null]);
        $this->invitations->shouldReceive('delete')->once()->with(7, 3)->andReturn(true);

        $this->service->cancelVet($this->owner, 'V001');
    }

    /** Linked, or signing in here with the card's address — and only while that login is active [443]. */
    public function test_a_vet_has_an_account_while_a_login_of_theirs_is_active(): void
    {
        $this->vets->shouldReceive('vet')->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη', 'email' => 'eleni@example.com']);
        $this->users->shouldReceive('byVet')->with(7, 'V001')->andReturn(null);
        $active = new User(['name' => 'Ελένη']);
        $active->active = true;
        $off = new User(['name' => 'Ελένη']);
        $off->active = false;
        $this->users->shouldReceive('memberByEmail')->with(7, 'eleni@example.com')->andReturn($active, $off, null, null);
        // Asked only where there is no active login: a waiting invitation, then one run out.
        $this->invitations->shouldReceive('pendingFor')->with(7, 'eleni@example.com')->times(3)->andReturn(
            null,
            (object) ['id' => 3, 'token_at' => now()->format('Y-m-d H:i:s')],
            (object) ['id' => 3, 'token_at' => now()->subDays(ClinicUserService::DAYS + 1)->format('Y-m-d H:i:s')],
        );

        $this->assertSame('account', $this->service->vetStanding(7, 'V001'));
        $this->assertSame('none', $this->service->vetStanding(7, 'V001'));
        $this->assertSame('invited', $this->service->vetStanding(7, 'V001'));
        $this->assertSame('none', $this->service->vetStanding(7, 'V001'));
    }

    /**
     * The card's address is held [454] while a colleague signs in as the vet
     * or an invitation waits on it — the account holder's own link holds
     * nothing, since nobody can remove them — and is free again after.
     */
    public function test_a_vets_address_is_held_while_a_colleague_or_an_invitation_hangs_off_it(): void
    {
        Tenant::set(7);
        $this->vets->shouldReceive('vet')->with('V001')->andReturn((object) ['veterinarian_id' => 'V001', 'name' => 'Ελένη', 'email' => 'Eleni@Example.com']);
        $colleague = new User(['name' => 'Ελένη']);
        $colleague->clinic_id = 7;
        $holder = new User(['name' => 'Κτηνιατρείο']);
        $this->users->shouldReceive('byVet')->with(7, 'V001')->andReturn($colleague, $holder, null, null);
        $this->invitations->shouldReceive('pendingFor')->with(7, 'eleni@example.com')->times(3)
            ->andReturn(null, (object) ['id' => 3, 'token_at' => now()->format('Y-m-d H:i:s')], null);

        $this->assertSame(['email'], array_keys($this->service->lockedFields('V001')));
        $this->assertSame([], $this->service->lockedFields('V001'));
        $this->assertSame(['email'], array_keys($this->service->lockedFields('V001')));
        $this->assertSame([], $this->service->lockedFields('V001'));
    }

    public function test_another_clinics_vet_holds_nothing(): void
    {
        Tenant::set(7);
        $this->vets->shouldReceive('vet')->with('V999')->andReturn(null);

        $this->assertSame([], $this->service->lockedFields('V999'));
    }

    /** Resending keeps the vet the invitation was sent for. */
    public function test_resending_keeps_the_vet(): void
    {
        $this->invitations->shouldReceive('find')->with(7, 3)->andReturn((object) [
            'id' => 3, 'user_id' => 7, 'email' => 'eleni@example.com', 'veterinarian_id' => 'V001',
            'token_at' => now()->format('Y-m-d H:i:s'), 'accepted_at' => null]);
        $this->users->shouldReceive('existsByEmail')->andReturn(false);
        $this->invitations->shouldReceive('remember')->once()
            ->with(7, 'eleni@example.com', Mockery::any(), Mockery::any(), 'V001');

        $this->service->resend($this->owner, 3);
        Mail::assertSent(ClinicInvitation::class);
    }

    /** A token that isn't one is never looked up: no query for a guess of the wrong shape. */
    public function test_a_token_of_the_wrong_shape_is_never_looked_up(): void
    {
        $this->invitations->shouldReceive('byToken')->never();

        $this->expectException(RecordException::class);
        $this->service->look('nope');
    }

    public function test_an_unknown_or_spent_token_is_not_found(): void
    {
        $this->invitations->shouldReceive('byToken')->andReturn(null);

        try {
            $this->service->look(self::TOKEN);
            $this->fail('accepted an unknown token');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_a_link_past_its_days_is_gone(): void
    {
        $this->invitations->shouldReceive('byToken')->andReturn(
            $this->invitation(['token_at' => now()->subDays(ClinicUserService::DAYS + 1)->format('Y-m-d H:i:s')]));

        try {
            $this->service->look(self::TOKEN);
            $this->fail('accepted an old link');
        } catch (RecordException $e) {
            $this->assertSame(410, $e->status);
        }
    }

    /** No date at all is no promise we can keep. */
    public function test_a_link_with_no_date_is_gone(): void
    {
        $this->invitations->shouldReceive('byToken')->andReturn($this->invitation(['token_at' => null]));

        $this->expectException(RecordException::class);
        $this->service->look(self::TOKEN);
    }

    public function test_a_closed_clinic_cannot_be_joined(): void
    {
        $this->invitations->shouldReceive('byToken')->andReturn($this->invitation(['clinic_active' => 0]));

        try {
            $this->service->look(self::TOKEN);
            $this->fail('joined a closed clinic');
        } catch (RecordException $e) {
            $this->assertSame(403, $e->status);
        }
    }

    /* ------------------------------------------------------------- resending */

    public function test_an_invitation_already_accepted_is_not_sent_again(): void
    {
        $this->invitations->shouldReceive('find')->with(7, 1)
            ->andReturn((object) ['id' => 1, 'user_id' => 7, 'email' => 'nurse@example.com',
                'token_at' => null, 'accepted_at' => '2026-10-30 10:00:00']);
        $this->invitations->shouldReceive('remember')->never();

        $this->expectException(RecordException::class);
        $this->service->resend($this->owner, 1);
    }

    public function test_resending_to_an_unknown_invitation_is_not_found(): void
    {
        $this->invitations->shouldReceive('find')->with(7, 99)->andReturn(null);

        try {
            $this->service->resend($this->owner, 99);
            $this->fail('resent nothing');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    /* ------------------------------------------------------------- the people */

    public function test_the_owner_is_the_first_of_the_people_and_is_marked(): void
    {
        $this->owner->created_at = Carbon::parse('2026-01-02 09:30:00');
        $this->users->shouldReceive('peopleOf')->with(7)->andReturn([]);
        $this->invitations->shouldReceive('pending')->with(7)->andReturn([]);

        $people = $this->service->people($this->owner);

        $this->assertCount(1, $people['people']);
        $this->assertTrue($people['people'][0]['is_owner']);
        $this->assertSame('2026-01-02 09:30', $people['people'][0]['joined_at']);
    }

    public function test_a_waiting_invitation_says_whether_its_link_has_run_out(): void
    {
        $this->users->shouldReceive('peopleOf')->andReturn([]);
        $this->invitations->shouldReceive('pending')->andReturn([
            (object) ['id' => 1, 'email' => 'fresh@example.com', 'token_at' => now()->format('Y-m-d H:i:s'), 'created_at' => null],
            (object) ['id' => 2, 'email' => 'stale@example.com',
                'token_at' => now()->subDays(ClinicUserService::DAYS + 1)->format('Y-m-d H:i:s'), 'created_at' => null],
        ]);

        $waiting = $this->service->people($this->owner)['invitations'];

        $this->assertFalse($waiting[0]['expired']);
        $this->assertTrue($waiting[1]['expired']);
    }

    public function test_removing_somebody_who_is_not_of_this_clinic_is_not_found(): void
    {
        $this->users->shouldReceive('personOf')->with(7, 99)->andReturn(null);

        try {
            $this->service->remove($this->owner, 99);
            $this->fail('removed a stranger');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_cancelling_an_invitation_that_is_not_there_is_not_found(): void
    {
        $this->invitations->shouldReceive('delete')->with(7, 99)->andReturn(false);

        try {
            $this->service->cancel($this->owner, 99);
            $this->fail('cancelled nothing');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }
}
