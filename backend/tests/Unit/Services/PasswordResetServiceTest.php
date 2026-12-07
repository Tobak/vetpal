<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Services\PasswordResetService;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * A clinic account's forgotten password, without a database. The rules worth
 * pinning: the answer never differs by address, the message goes **before**
 * the hash is kept, and a link is read and spent apart.
 */
class PasswordResetServiceTest extends TestCase
{
    private MockInterface&PasswordResetRepository $links;

    private MockInterface&UserRepository $users;

    private PasswordResetService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->links = Mockery::mock(PasswordResetRepository::class);
        $this->users = Mockery::mock(UserRepository::class);
        $this->service = new PasswordResetService($this->links, $this->users);
    }

    private function account(): User
    {
        $user = new User(['name' => 'Κτηνιατρείο', 'email' => 'vet@example.com', 'locale' => 'el']);
        $user->id = 7;

        return $user;
    }

    private function link(?string $at = null): object
    {
        return (object) ['email' => 'vet@example.com', 'created_at' => $at ?? now()->format('Y-m-d H:i:s')];
    }

    public function test_a_link_goes_out_to_an_account_and_only_its_hash_is_kept(): void
    {
        Mail::fake();
        $this->links->shouldReceive('accountFor')->once()->with('vet@example.com')->andReturn($this->account());
        $kept = null;
        $this->links->shouldReceive('remember')->once()
            ->with('vet@example.com', Mockery::pattern('/^[0-9a-f]{64}$/'), Mockery::type('string'))
            ->andReturnUsing(function (string $email, string $hash) use (&$kept) {
                $kept = $hash;
            });

        $this->service->requestLink('  vet@example.com ');

        Mail::assertSent(PasswordResetLink::class, function (PasswordResetLink $mail) use (&$kept) {
            $this->assertMatchesRegularExpression('~^https://vetpal\.net/reset-password/[0-9a-f]{64}$~', $mail->link);
            $this->assertSame($kept, hash('sha256', substr($mail->link, -64)), 'the token itself is kept nowhere');
            $this->assertSame(60, $mail->minutes);

            return $mail->hasTo('vet@example.com') && $mail->locale === 'en';
        });
    }

    public function test_a_welcome_goes_out_marked_as_one_and_only_its_hash_is_kept(): void
    {
        Mail::fake();
        $this->links->shouldReceive('remember')->once()
            ->with('vet@example.com', Mockery::pattern('/^[0-9a-f]{64}$/'), Mockery::type('string'));

        $this->service->welcome($this->account());

        Mail::assertSent(PasswordResetLink::class, function (PasswordResetLink $mail) {
            $this->assertMatchesRegularExpression('~^https://vetpal\.net/reset-password/[0-9a-f]{64}\?welcome=1$~', $mail->link);

            return $mail->welcome && $mail->hasTo('vet@example.com');
        });
    }

    /** Unlike a forgotten password's, a welcome that did not go says so: the sign-up takes its account back. */
    public function test_a_welcome_the_server_refused_throws_and_keeps_no_link(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));
        $this->links->shouldNotReceive('remember');

        $this->expectException(RuntimeException::class);
        $this->service->welcome($this->account());
    }

    /** The account is kept in Greek; the page asking was in Italian, and that is what is read. */
    public function test_the_message_is_in_the_language_of_the_page_that_asked(): void
    {
        Mail::fake();
        app()->setLocale('it');
        $this->links->shouldReceive('accountFor')->andReturn($this->account());
        $this->links->shouldReceive('remember');

        $this->service->requestLink('vet@example.com');

        Mail::assertSent(PasswordResetLink::class, fn (PasswordResetLink $mail) => $mail->locale === 'it');
    }

    public function test_nothing_goes_out_for_an_address_no_account_signs_in_with(): void
    {
        Mail::fake();
        $this->links->shouldReceive('accountFor')->once()->andReturn(null);
        $this->links->shouldNotReceive('remember');

        $this->service->requestLink('nobody@example.com');

        Mail::assertNothingSent();
    }

    public function test_nonsense_is_not_even_looked_up(): void
    {
        Mail::fake();
        $this->links->shouldNotReceive('accountFor');

        foreach (['', 'not-an-address', ['vet@example.com'], null] as $email) {
            $this->service->requestLink($email);
        }

        Mail::assertNothingSent();
    }

    public function test_a_message_the_server_refused_leaves_no_link_and_tells_nobody(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));
        $this->links->shouldReceive('accountFor')->andReturn($this->account());
        $this->links->shouldNotReceive('remember');

        $this->service->requestLink('vet@example.com'); // no exception

        $this->addToAssertionCount(1);
    }

    public function test_reading_a_link_spends_nothing(): void
    {
        $this->links->shouldReceive('byToken')->once()->andReturn($this->link());
        $this->links->shouldNotReceive('spend');

        $this->assertSame(['email' => 'vet@example.com'], $this->service->look(str_repeat('ab', 32)));
    }

    public function test_a_malformed_token_is_not_looked_up(): void
    {
        $this->links->shouldNotReceive('byToken');

        $this->expectException(RecordException::class);
        $this->service->look('nope');
    }

    public function test_a_link_older_than_an_hour_is_refused(): void
    {
        $this->links->shouldReceive('byToken')->andReturn($this->link(now()->subMinutes(61)->format('Y-m-d H:i:s')));

        try {
            $this->service->look(str_repeat('ab', 32));
            $this->fail('an old link was accepted');
        } catch (RecordException $e) {
            $this->assertSame(410, $e->status);
        }
    }

    public function test_a_reset_sets_the_password_and_ends_every_session(): void
    {
        $token = str_repeat('ab', 32);
        $account = $this->account();
        $this->links->shouldReceive('byToken')->andReturn($this->link());
        $this->links->shouldReceive('spend')->once()->with(hash('sha256', $token))->andReturn(true);
        $this->links->shouldReceive('accountFor')->with('vet@example.com')->andReturn($account);
        $this->users->shouldReceive('resetPassword')->once()->with($account, 'Zymologist7-Vet');
        $this->users->shouldReceive('endSessionsOf')->once()->with(7);

        $this->service->reset($token, 'Zymologist7-Vet');
    }

    public function test_a_link_spent_meanwhile_changes_nothing(): void
    {
        $this->links->shouldReceive('byToken')->andReturn($this->link());
        $this->links->shouldReceive('spend')->andReturn(false);
        $this->users->shouldNotReceive('resetPassword');

        try {
            $this->service->reset(str_repeat('ab', 32), 'Zymologist7-Vet');
            $this->fail('a spent link was accepted');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }
}
