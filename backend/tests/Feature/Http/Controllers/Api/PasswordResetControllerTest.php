<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * «Forgot your password?» over the API: the answer never says whether the
 * address is an account, a link works once and for an hour, and a reset ends
 * every session the account had.
 */
class PasswordResetControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const NO_TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    private const FROM_APP = ['Referer' => 'http://localhost/'];

    private const PASSWORD = 'Zymologist7-Vet';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'http://localhost/backend/public']);
        $this->seedClinic();
    }

    /** @return list<SentMessage> */
    private function sent(): array
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return array_values($transport->messages()->all());
    }

    private function tokenSent(): string
    {
        $messages = $this->sent();
        $this->assertNotEmpty($messages, 'nothing was sent');
        $email = end($messages)->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        preg_match('~/reset-password/([0-9a-f]{64})~', (string) $email->getHtmlBody(), $m);

        return $m[1] ?? '';
    }

    private function askAndGetToken(): string
    {
        $this->postJson('/api/password-link', ['email' => 'vet@example.com'], self::FROM_APP)->assertStatus(202);

        return $this->tokenSent();
    }

    public function test_asking_for_a_link_answers_the_same_for_any_address(): void
    {
        $known = $this->postJson('/api/password-link', ['email' => 'vet@example.com'], self::FROM_APP);
        $known->assertStatus(202)
            ->assertJsonPath('message', 'If an account signs in with that address, a link is on its way to it.');
        $this->assertCount(1, $this->sent());

        $this->postJson('/api/password-link', ['email' => 'nobody@example.com'], self::FROM_APP)
            ->assertStatus(202)->assertExactJson($known->json());
        $this->postJson('/api/password-link', ['email' => 'not-an-address'], self::FROM_APP)
            ->assertStatus(202)->assertExactJson($known->json());
        $this->assertCount(1, $this->sent(), 'nothing was sent to an address that is no account');
    }

    public function test_only_the_hash_of_the_token_is_kept_and_asking_again_replaces_it(): void
    {
        $first = $this->askAndGetToken();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'vet@example.com', 'token' => hash('sha256', $first)]);
        $this->assertDatabaseMissing('password_reset_tokens', ['token' => $first]);

        $second = $this->askAndGetToken();
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        $this->getJson("/api/password-reset/$first", self::FROM_APP)->assertNotFound();
        $this->getJson("/api/password-reset/$second", self::FROM_APP)->assertOk()->assertExactJson(['email' => 'vet@example.com']);
    }

    public function test_a_reset_sets_the_password_works_once_and_ends_every_session(): void
    {
        $token = $this->askAndGetToken();
        DB::table('sessions')->insert(['id' => 'elsewhere', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        $remembered = User::find($this->user->id)?->getRememberToken();

        $this->postJson("/api/password-reset/$token", ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], self::FROM_APP)
            ->assertOk()->assertJsonPath('message', 'Your password was changed. Sign in with the new one.');

        $user = User::findOrFail($this->user->id);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertNotSame($remembered, $user->getRememberToken(), 'a remembered browser does not sign itself back in');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertGuest('web');

        $this->postJson("/api/password-reset/$token", ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], self::FROM_APP)
            ->assertNotFound();
    }

    public function test_the_password_policy_applies(): void
    {
        $token = $this->askAndGetToken();

        $this->postJson("/api/password-reset/$token", ['password' => 'short', 'password_confirmation' => 'short'], self::FROM_APP)
            ->assertStatus(422);
        $this->postJson("/api/password-reset/$token", ['password' => self::PASSWORD, 'password_confirmation' => 'Other7-Password'], self::FROM_APP)
            ->assertStatus(422);

        $this->getJson("/api/password-reset/$token", self::FROM_APP)->assertOk(); // a refusal spends nothing
    }

    public function test_a_link_older_than_an_hour_is_refused(): void
    {
        $token = $this->askAndGetToken();
        $this->travel(61)->minutes();

        $this->getJson("/api/password-reset/$token", self::FROM_APP)->assertStatus(410);
        $this->postJson("/api/password-reset/$token", ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], self::FROM_APP)
            ->assertStatus(410);
    }

    public function test_the_message_is_written_in_the_language_the_page_was_in(): void
    {
        $this->postJson('/api/password-link', ['email' => 'vet@example.com'], self::FROM_APP + ['X-Locale' => 'es'])
            ->assertStatus(202);

        $messages = $this->sent();
        $email = end($messages)->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertStringContainsString('minutos', (string) $email->getHtmlBody());
    }

    public function test_an_unknown_or_malformed_token_is_a_404(): void
    {
        $this->getJson('/api/password-reset/'.self::NO_TOKEN, self::FROM_APP)->assertNotFound();
        $this->getJson('/api/password-reset/not-a-token', self::FROM_APP)->assertNotFound();
    }
}
