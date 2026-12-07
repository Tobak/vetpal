<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Mail\PortalPasswordLink;
use App\Mail\PortalSignIn;
use App\Models\PortalUser;
use App\Repositories\PortalLinkRepository;
use App\Repositories\PushSubscriptionRepository;
use App\Services\AuthService;
use App\Services\PortalAccountService;
use App\Services\PortalAuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * The way into the portal, without a database.
 *
 * The three rules it is worth pinning here: the answer never says whether the
 * address is known; the message goes **before** the hash is kept, so a
 * refused one leaves no link behind that was never sent; and a link is read
 * and spent apart, because mail scanners follow links by themselves.
 */
class PortalAuthServiceTest extends TestCase
{
    private MockInterface&PortalLinkRepository $accounts;

    private MockInterface&PortalAccountService $portalAccounts;

    private MockInterface&PushSubscriptionRepository $devices;

    private MockInterface&AuthService $clinicAuth;

    private PortalAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->accounts = Mockery::mock(PortalLinkRepository::class);
        $this->portalAccounts = Mockery::mock(PortalAccountService::class);
        $this->devices = Mockery::mock(PushSubscriptionRepository::class);
        // A password set or reset drops every device of the account; a test that
        // is not about that simply lets it happen.
        $this->devices->shouldReceive('forgetAll')->byDefault();
        $this->clinicAuth = Mockery::mock(AuthService::class);
        $this->service = new PortalAuthService($this->accounts, $this->portalAccounts, $this->devices, $this->clinicAuth);
    }

    private function link(string $email = 'maria@example.com', ?string $at = null): object
    {
        return (object) ['id' => 3, 'email' => $email, 'token_at' => $at ?? now()->format('Y-m-d H:i:s')];
    }

    /* --------------------------------------------------------- asking for one */

    public function test_a_link_goes_out_for_an_address_some_clinic_lists(): void
    {
        Mail::fake();
        $this->portalAccounts->shouldReceive('listed')->once()->with('maria@example.com')->andReturn(true);
        $this->accounts->shouldReceive('byEmail')->once()->andReturn(null);
        $this->accounts->shouldReceive('remember')->once()
            ->with('maria@example.com', Mockery::pattern('/^[0-9a-f]{64}$/'), Mockery::type('string'));

        $this->service->requestLink('  Maria@Example.com ');

        Mail::assertSent(PortalPasswordLink::class, function (PortalPasswordLink $mail) {
            $this->assertStringStartsWith('https://vetpal.net/portal/password/', $mail->link);
            $this->assertFalse($mail->exists);

            return true;
        });
    }

    /**
     * The owner is written to by whichever clinic saved their row, so the link
     * can't come from the request: PORTAL_URL says where the portal is, and a
     * clinic working on the developer's XAMPP sends the same address as the
     * live site does.
     */
    public function test_the_link_points_at_the_portal_the_env_names(): void
    {
        Mail::fake();
        config(['app.portal_url' => 'https://vetpal.net/portal', 'app.url' => 'http://localhost/vetpal/backend/public']);
        $this->portalAccounts->shouldReceive('listed')->once()->andReturn(true);
        $this->accounts->shouldReceive('byEmail')->once()->andReturn(null);
        $this->accounts->shouldReceive('remember')->once();

        $this->service->requestLink('maria@example.com');

        Mail::assertSent(PortalPasswordLink::class, function (PortalPasswordLink $mail) {
            $this->assertStringStartsWith('https://vetpal.net/portal/password/', $mail->link);

            return true;
        });
    }

    public function test_nothing_goes_out_for_an_address_nobody_lists(): void
    {
        Mail::fake();
        $this->portalAccounts->shouldReceive('listed')->once()->with('nobody@example.com')->andReturn(false);
        $this->accounts->shouldNotReceive('remember');

        $this->service->requestLink('nobody@example.com');

        Mail::assertNothingSent();
    }

    public function test_nonsense_is_not_even_asked_about(): void
    {
        Mail::fake();
        $this->portalAccounts->shouldNotReceive('listed');

        $this->service->requestLink('not-an-address');
        $this->service->requestLink(null);
        $this->service->requestLink(str_repeat('a', 250).'@example.com');

        Mail::assertNothingSent();
    }

    /** A refused message leaves no link behind that was never sent. */
    public function test_a_message_the_server_refused_keeps_no_hash(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('the mail server said no'));
        $this->portalAccounts->shouldReceive('listed')->once()->andReturn(true);
        $this->accounts->shouldReceive('byEmail')->once()->andReturn(null);
        $this->accounts->shouldNotReceive('remember');

        $this->service->requestLink('maria@example.com'); // and says nothing, as for any address

        $this->addToAssertionCount(1); // it got here, and remember() was never called
    }

    public function test_a_forgotten_password_is_the_same_flow_worded_differently(): void
    {
        Mail::fake();
        $this->portalAccounts->shouldReceive('listed')->once()->andReturn(true);
        $this->accounts->shouldReceive('byEmail')->once()->andReturn(new PortalUser(['email' => 'maria@example.com']));
        $this->accounts->shouldReceive('remember')->once();

        $this->service->requestLink('maria@example.com');

        Mail::assertSent(PortalPasswordLink::class, fn (PortalPasswordLink $mail) => $mail->exists === true);
    }

    /* --------------------------------------- offered when an address is confirmed */

    public function test_confirming_an_address_offers_the_portal_to_somebody_without_an_account(): void
    {
        Mail::fake();
        $this->accounts->shouldReceive('byEmail')->with('maria@example.com')->andReturn(null);
        $this->portalAccounts->shouldReceive('listed')->once()->andReturn(true);
        $this->accounts->shouldReceive('remember')->once();

        $this->service->offerThePortal('maria@example.com');

        Mail::assertSent(PortalPasswordLink::class, fn (PortalPasswordLink $mail) => $mail->exists === false);
    }

    /**
     * Something goes out either way — but never a one-time password link to
     * somebody who did not ask for one: to a reader with an account that
     * message is the forgotten-password one, and «somebody asked for a new
     * password» is an alarming thing to receive for confirming an address.
     */
    public function test_an_owner_who_already_has_a_way_in_is_told_where_to_read_instead(): void
    {
        Mail::fake();
        $this->accounts->shouldReceive('byEmail')->with('maria@example.com')
            ->andReturn(new PortalUser(['email' => 'maria@example.com']));
        $this->portalAccounts->shouldNotReceive('listed');
        $this->accounts->shouldNotReceive('remember');

        $this->service->offerThePortal('maria@example.com');

        Mail::assertNotSent(PortalPasswordLink::class);
        Mail::assertSent(PortalSignIn::class, function (PortalSignIn $mail) {
            $this->assertSame('https://vetpal.net/portal', $mail->link);
            $this->assertSame('maria@example.com', $mail->address);

            return true;
        });
    }

    public function test_the_offer_never_throws(): void
    {
        $this->accounts->shouldReceive('byEmail')->andThrow(new RuntimeException('the database is on fire'));

        $this->service->offerThePortal('maria@example.com');

        $this->addToAssertionCount(1); // it got here: a confirmation is never undone by this
    }

    /* ------------------------------------------------------------ reading one */

    public function test_reading_a_link_spends_nothing(): void
    {
        $this->accounts->shouldReceive('byToken')->once()->andReturn($this->link());
        $this->accounts->shouldReceive('byEmail')->once()->andReturn(null);
        $this->accounts->shouldNotReceive('spend');

        $this->assertSame(['email' => 'maria@example.com', 'exists' => false, 'name' => ''],
            $this->service->look(str_repeat('a', 64)));
    }

    public function test_a_malformed_token_never_reaches_a_query(): void
    {
        $this->accounts->shouldNotReceive('byToken');

        $this->expectException(RecordException::class);
        $this->service->look('not-a-token');
    }

    public function test_an_unknown_or_spent_link_is_a_404(): void
    {
        $this->accounts->shouldReceive('byToken')->once()->andReturn(null);

        try {
            $this->service->look(str_repeat('a', 64));
            $this->fail('an unknown link was accepted');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_a_link_older_than_the_week_is_a_410(): void
    {
        $this->accounts->shouldReceive('byToken')->once()
            ->andReturn($this->link(at: now()->subDays(PortalAuthService::DAYS + 1)->format('Y-m-d H:i:s')));

        try {
            $this->service->look(str_repeat('a', 64));
            $this->fail('a stale link was accepted');
        } catch (RecordException $e) {
            $this->assertSame(410, $e->status);
        }
    }

    public function test_a_link_with_no_date_at_all_is_no_promise_we_can_keep(): void
    {
        $this->accounts->shouldReceive('byToken')->once()->andReturn($this->link(at: ''));

        $this->expectException(RecordException::class);
        $this->service->look(str_repeat('a', 64));
    }

    /**
     * A password set or reset signs the other devices out
     * (App\Http\Middleware\EnsurePortalSession). It drops the devices being
     * **told** as well, for the same reason: a password changed because
     * somebody else had the phone must not leave that phone being told when
     * the owner's animals are seen. One still in their own hands re-registers
     * by itself on their next visit, with no prompt (core/push.ts `sync`).
     */
    public function test_a_new_password_stops_every_device_being_told(): void
    {
        $user = new PortalUser(['name' => 'Μαρία', 'email' => 'maria@example.com']);
        $user->id = 4;
        $this->accounts->shouldReceive('update')->once();
        $this->devices->shouldReceive('forgetAll')->once()->with(4);

        $this->service->changePassword(new Request, $user, 'Zymologist7-Owner');
    }

    /* ------------------------------------------------------- what it hands out */

    public function test_what_the_portal_may_know_about_its_reader(): void
    {
        $user = new PortalUser(['name' => 'Μαρία', 'email' => 'maria@example.com', 'locale' => 'el',
            'password' => 'Zymologist7-Owner']);
        $user->id = 4;

        // Never the password hash, and nothing of any clinic's. The push key is
        // the VAPID public half — public by its nature, every subscriber is
        // handed the same one — and null while there is none configured, which
        // is how the settings page knows to draw no notifications card.
        $this->assertSame(['id' => 4, 'name' => 'Μαρία', 'email' => 'maria@example.com', 'locale' => 'el',
            'push_key' => null], $this->service->publicUser($user));

        config(['webpush.public_key' => 'a-public-key', 'webpush.private_key' => 'a-private-key']);
        $this->assertSame('a-public-key', $this->service->publicUser($user)['push_key']);
    }
}
