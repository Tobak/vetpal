<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Mail\OwnerEmailConfirmation;
use App\Repositories\OwnerEmailRepository;
use App\Services\OwnerEmailService;
use App\Services\PortalAuthService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Who gets a link, who doesn't, and what happens when one comes back: the
 * rules on their own, with the rows mocked.
 */
class OwnerEmailServiceTest extends TestCase
{
    /** A token of the right shape, so the service looks it up at all. */
    private const TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    /** @var MockInterface&OwnerEmailRepository */
    private MockInterface $owners;

    /** @var MockInterface&PortalAuthService */
    private MockInterface $portal;

    private OwnerEmailService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Tenant::set(7);
        config(['mail.locale' => null, 'mail.test_to.address' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->owners = Mockery::mock(OwnerEmailRepository::class);
        $this->owners->shouldReceive('clinic')->with(7)
            ->andReturn((object) ['name' => 'Κτηνιατρείο Αθηνών', 'email' => 'clinic@example.com', 'locale' => 'el'])->byDefault();
        // Confirming an address offers the owner the portal; what that does is
        // App\Services\PortalAuthService's own business and its own tests.
        $this->portal = Mockery::mock(PortalAuthService::class);
        $this->portal->shouldReceive('offerThePortal')->byDefault();
        $this->service = new OwnerEmailService($this->owners, $this->portal);
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An owner's row as the rules read it. */
    private function owner(array $row = []): object
    {
        return (object) array_merge([
            'owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
            'email_confirmed_as' => null, 'email_confirmed_at' => null,
            'email_token' => null, 'email_token_for' => null, 'email_token_at' => null,
            'notify' => 'yes', 'portal_invite' => 'yes',
        ], $row);
    }

    private function stored(array $row = []): void
    {
        $this->owners->shouldReceive('find')->with('O001')->andReturn($this->owner($row));
    }

    /** The link of the one message sent, and the hash that was kept of it. */
    private function sentLink(): string
    {
        $link = '';
        Mail::assertSent(OwnerEmailConfirmation::class, function (OwnerEmailConfirmation $mail) use (&$link) {
            $link = $mail->link;

            return true;
        });

        return $link;
    }

    /* ---------------------------------------------------- the clinic's own button */

    public function test_a_link_is_sent_and_only_its_hash_is_kept(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->stored();
        $kept = [];
        $this->owners->shouldReceive('setToken')->once()
            ->andReturnUsing(function (...$args) use (&$kept) {
                $kept = $args;
            });

        $sent = $this->service->send('O001');

        $this->assertSame(['email' => 'maria@example.com', 'sent_at' => '2026-10-29 12:00'], $sent);
        // The token travels in the link and nowhere else; the row keeps its hash.
        $link = $this->sentLink();
        $this->assertStringStartsWith('https://vetpal.net/confirm-email/', $link);
        $token = substr($link, strrpos($link, '/') + 1);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame(['O001', hash('sha256', $token), 'maria@example.com', '2026-10-29 12:00:00'], $kept);
        $this->assertNotSame($token, $kept[1]);
    }

    public function test_an_unknown_owner_is_not_found(): void
    {
        $this->owners->shouldReceive('find')->with('O404')->andReturnNull();
        $this->owners->shouldNotReceive('setToken');

        $this->expectException(RecordException::class);
        $this->service->send('O404');
    }

    public function test_an_owner_without_an_address_has_nothing_to_confirm(): void
    {
        $this->stored(['email' => null]);
        $this->owners->shouldNotReceive('setToken');

        $this->expectExceptionMessage('This owner has no email address, so there is nothing to confirm.');
        $this->service->send('O001');
    }

    public function test_an_address_already_confirmed_is_not_asked_about_again(): void
    {
        $this->stored(['email_confirmed_as' => 'maria@example.com', 'email_confirmed_at' => '2026-10-01 10:00:00']);
        $this->owners->shouldNotReceive('setToken');

        $this->expectExceptionMessage('This address is confirmed already.');
        $this->service->send('O001');
    }

    /** A message the mail server refused leaves no link behind that was never sent. */
    public function test_a_refused_message_keeps_no_link(): void
    {
        $this->stored();
        $this->owners->shouldNotReceive('setToken');
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $this->expectExceptionMessage('The confirmation message could not be sent. Please try again.');
        $this->service->send('O001');
    }

    /* ------------------------------------------------------------- after a save */

    public function test_an_unconfirmed_address_is_sent_a_link_when_the_owner_is_saved(): void
    {
        $this->stored();
        $this->owners->shouldReceive('setToken')->once();

        $this->service->afterSave('O001');
        Mail::assertSent(OwnerEmailConfirmation::class);
    }

    /**
     * And nothing is sent where there is nothing to ask: a confirmed address,
     * no address at all, or an address a live link is already out for —
     * correcting the owner's phone number is no reason to write to them again.
     */
    public function test_nothing_is_sent_where_there_is_nothing_to_ask(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $quiet = [
            'confirmed' => ['email_confirmed_as' => 'maria@example.com'],
            'no address' => ['email' => null],
            'a link already out for it' => ['email_token' => 'hash', 'email_token_for' => 'maria@example.com',
                'email_token_at' => '2026-10-27 09:00:00'],
        ];
        foreach ($quiet as $why => $row) {
            $owners = Mockery::mock(OwnerEmailRepository::class);
            $owners->shouldReceive('find')->with('O001')->andReturn($this->owner($row));
            $owners->shouldNotReceive('setToken');

            (new OwnerEmailService($owners, $this->portal))->afterSave('O001');
            $this->assertCount(0, Mail::sent(OwnerEmailConfirmation::class), $why);
        }
    }

    /** A link out for the address the clinic has since changed is no link for this one. */
    public function test_a_changed_address_is_sent_its_own_link(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->stored(['email' => 'maria@work.example.com', 'email_token' => 'hash',
            'email_token_for' => 'maria@example.com', 'email_token_at' => '2026-10-29 09:00:00']);
        $this->owners->shouldReceive('setToken')->once();

        $this->service->afterSave('O001');
        Mail::assertSent(OwnerEmailConfirmation::class, fn (OwnerEmailConfirmation $m) => $m->address === 'maria@work.example.com');
    }

    /** A link nobody followed in time is no longer a link: saving the owner sends another. */
    public function test_a_link_too_old_to_work_is_replaced(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->stored(['email_token' => 'hash', 'email_token_for' => 'maria@example.com',
            'email_token_at' => '2026-10-20 09:00:00']);
        $this->owners->shouldReceive('setToken')->once();

        $this->service->afterSave('O001');
        Mail::assertSent(OwnerEmailConfirmation::class);
    }

    /** A save is not undone by a mail server: the owner is saved either way. */
    public function test_a_refused_message_after_a_save_throws_nothing(): void
    {
        $this->stored();
        // Nothing is kept of a message that didn't go, and nothing is thrown either:
        // the only assertions here are Mockery's, and that this returns at all.
        $this->owners->shouldNotReceive('setToken');
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $this->service->afterSave('O001');
    }

    /* ------------------------------------------------------- the link coming back */

    /* ------------------------------------- a save that makes the portal worth offering */

    /** Changed to the address the owner already confirmed: no link to send, so the portal instead. */
    public function test_changing_to_a_confirmed_address_offers_the_portal(): void
    {
        $this->stored(['email_confirmed_as' => 'maria@example.com']);
        $this->portal->shouldReceive('offerThePortal')->once()->with('maria@example.com');

        $this->service->afterSave('O001', ['email' => 'maria@work.example.com', 'portal_invite' => 'yes']);
        Mail::assertNothingSent();
    }

    /** «Invite to the owners' portal» switched back on, the address confirmed: the invitation goes. */
    public function test_switching_the_invitation_on_for_a_confirmed_address_offers_the_portal(): void
    {
        $this->stored(['email_confirmed_as' => 'maria@example.com']);
        $this->portal->shouldReceive('offerThePortal')->once()->with('maria@example.com');

        $this->service->afterSave('O001', ['email' => 'maria@example.com', 'portal_invite' => 'no']);
    }

    /**
     * And not otherwise: a save that touched neither, a new owner, an
     * unconfirmed address (that one is sent its link), an owner the clinic
     * does not invite, or one who wants no messages.
     */
    public function test_the_portal_is_offered_only_where_the_save_made_it_due(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $confirmed = ['email_confirmed_as' => 'maria@example.com'];
        $wasOff = ['email' => 'maria@example.com', 'portal_invite' => 'no'];
        $quiet = [
            'nothing that matters changed' => [$confirmed, ['email' => 'Maria@Example.com ', 'portal_invite' => 'yes']],
            'a new owner' => [$confirmed, []],
            'unconfirmed' => [['email_token' => 'hash', 'email_token_for' => 'maria@example.com',
                'email_token_at' => '2026-10-29 09:00:00'], $wasOff],
            'not invited' => [$confirmed + ['portal_invite' => 'no'], ['email' => 'maria@work.example.com', 'portal_invite' => 'no']],
            'wants no messages' => [$confirmed + ['notify' => 'no'], $wasOff],
        ];
        foreach ($quiet as $why => [$row, $before]) {
            $owners = Mockery::mock(OwnerEmailRepository::class);
            $owners->shouldReceive('find')->with('O001')->andReturn($this->owner($row));
            $portal = Mockery::mock(PortalAuthService::class);
            $portal->shouldNotReceive('offerThePortal');

            (new OwnerEmailService($owners, $portal))->afterSave('O001', $before);
            $this->addToAssertionCount(1); // $why: Mockery fails the test on an offer
        }
    }

    public function test_a_link_says_what_it_is_for_before_anything_is_confirmed(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->link(['email_token_at' => '2026-10-28 09:00:00']);
        $this->owners->shouldNotReceive('confirm');

        $this->assertSame(['owner' => 'Μαρία Παπαδοπούλου', 'clinic' => 'Κτηνιατρείο Αθηνών',
            'email' => 'maria@example.com', 'confirmed' => false], $this->service->look(self::TOKEN));
    }

    public function test_following_the_link_confirms_the_address_it_was_sent_to(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->link(['email_token_at' => '2026-10-28 09:00:00']);
        $this->owners->shouldReceive('confirm')->once()
            ->with('O001', 'maria@example.com', '2026-10-29 12:00:00')->andReturnTrue();

        $done = $this->service->confirm(self::TOKEN);
        $this->assertTrue($done['confirmed']);
        $this->assertSame('maria@example.com', $done['email']);
    }

    /** The one moment an owner has proved they read mail at an address a clinic lists. */
    public function test_confirming_offers_the_owner_the_portal(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->link(['email_token_at' => '2026-10-28 09:00:00']);
        $this->owners->shouldReceive('confirm')->once()->andReturnTrue();
        $this->portal->shouldReceive('offerThePortal')->once()->with('maria@example.com');

        $this->service->confirm(self::TOKEN);
    }

    /** A confirmation that did not happen offers nothing. */
    public function test_an_address_changed_since_the_link_went_out_offers_nothing(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->link(['email_token_at' => '2026-10-28 09:00:00']);
        $this->owners->shouldReceive('confirm')->once()->andReturnFalse();
        $this->portal->shouldNotReceive('offerThePortal');

        $this->expectException(RecordException::class);
        $this->service->confirm(self::TOKEN);
    }

    public function test_a_token_nobody_holds_is_not_found(): void
    {
        $this->owners->shouldReceive('byToken')->andReturnNull();

        $this->expectExceptionMessage('This link has already been used, or there is no such link. Ask the clinic for a new one.');
        $this->service->confirm(self::TOKEN);
    }

    /** Nothing that isn't one of our tokens is even looked up. */
    public function test_anything_that_is_not_a_token_is_not_looked_up(): void
    {
        $this->owners->shouldNotReceive('byToken');

        foreach (['', 'abc', str_repeat('z', 64), self::TOKEN.'0'] as $no) {
            try {
                $this->service->look($no);
                $this->fail('looked up '.var_export($no, true));
            } catch (RecordException $e) {
                $this->assertSame(404, $e->status);
            }
        }
    }

    public function test_a_link_past_the_days_we_promised_is_gone(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->link(['email_token_at' => '2026-10-20 09:00:00']);
        $this->owners->shouldNotReceive('confirm');

        try {
            $this->service->confirm(self::TOKEN);
            $this->fail('an old link worked');
        } catch (RecordException $e) {
            $this->assertSame(410, $e->status);
            $this->assertStringContainsString('7', $e->errors[0]);
        }
    }

    /** The address was changed after the link went out: the row doesn't match, and it says so. */
    public function test_an_address_changed_since_the_link_went_out_is_refused(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->link(['email_token_at' => '2026-10-28 09:00:00']);
        $this->owners->shouldReceive('confirm')->once()->andReturnFalse();

        try {
            $this->service->confirm(self::TOKEN);
            $this->fail('a changed address was confirmed');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    /** The link the token finds, across clinics, with its clinic. */
    private function link(array $row = []): void
    {
        $this->owners->shouldReceive('byToken')->with(hash('sha256', self::TOKEN))->andReturn((object) array_merge([
            'user_id' => 7, 'owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
            'email_token_for' => 'maria@example.com', 'email_token_at' => '2026-10-29 09:00:00',
            'clinic' => 'Κτηνιατρείο Αθηνών', 'clinic_email' => 'clinic@example.com', 'clinic_locale' => 'el',
        ], $row));
    }
}
