<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Services\OwnerEmailService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Confirming an animal owner's email address over the API: the clinic's own
 * «send the link again», and the two public routes the owner's mail opens —
 * which carry no login and no clinic, only the token.
 */
class OwnerEmailControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const NO_TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com'])->owner_id;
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
        preg_match('~/confirm-email/([0-9a-f]{64})~', (string) $sent->getHtmlBody(), $m);

        return $m[1] ?? '';
    }

    private function confirmedAs(): ?string
    {
        return Tenant::table('owners')->where('owner_id', $this->owner)->value('email_confirmed_as');
    }

    /* --------------------------------------------------------- the clinic's own */

    public function test_the_clinic_sends_the_owner_the_link(): void
    {
        $sent = $this->api()->postJson("/api/owners/{$this->owner}/email-confirmation");

        $sent->assertOk()->assertJsonPath('email', 'maria@example.com');
        $this->assertStringContainsString('maria@example.com', $sent->json('message'));
        $this->assertNotSame('', $this->tokenSent());
    }

    public function test_an_owner_of_another_clinic_is_not_there_to_send_to(): void
    {
        // The code exists — in another clinic — so it is this clinic's answer that counts.
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->create('owners', ['name' => 'Άλλος', 'email' => 'other@example.com']));

        $this->api()->postJson('/api/owners/O999/email-confirmation')->assertNotFound();
    }

    public function test_sending_the_link_needs_a_login(): void
    {
        $this->postJson("/api/owners/{$this->owner}/email-confirmation")->assertUnauthorized();
    }

    /* ------------------------------------------------- what the owner's mail opens */

    /** Reading the link needs no account: the owner has none and never will. */
    public function test_the_link_says_what_it_is_for_without_a_login(): void
    {
        $this->api()->postJson("/api/owners/{$this->owner}/email-confirmation")->assertOk();
        $token = $this->tokenSent();

        $this->getJson("/api/owner-email/$token")->assertOk()->assertJson([
            'owner' => 'Μαρία Παπαδοπούλου',
            'clinic' => $this->user->name,
            'email' => 'maria@example.com',
            'confirmed' => false,
        ]);
        // Reading it confirms nothing: a mail scanner following the link answers for nobody.
        $this->assertNull($this->confirmedAs());
    }

    public function test_pressing_the_button_confirms_the_address_once(): void
    {
        $this->api()->postJson("/api/owners/{$this->owner}/email-confirmation")->assertOk();
        $token = $this->tokenSent();

        $this->postJson("/api/owner-email/$token/confirm")->assertOk()->assertJson(['confirmed' => true]);
        $this->assertSame('maria@example.com', $this->confirmedAs());

        // The link is spent: a second press finds nothing.
        $this->postJson("/api/owner-email/$token/confirm")->assertNotFound();
    }

    public function test_a_token_nobody_holds_is_not_found(): void
    {
        $this->getJson('/api/owner-email/'.self::NO_TOKEN)->assertNotFound();
        $this->postJson('/api/owner-email/'.self::NO_TOKEN.'/confirm')->assertNotFound();
    }

    /** Anything that is not one of our tokens doesn't even reach the controller. */
    public function test_anything_that_is_not_a_token_is_not_a_route(): void
    {
        foreach (['abc', 'ABCDEF', str_repeat('z', 64), self::NO_TOKEN.'0'] as $no) {
            $this->getJson("/api/owner-email/$no")->assertNotFound();
            $this->postJson("/api/owner-email/$no/confirm")->assertNotFound();
        }
    }

    /** A link too old to work says so, rather than quietly doing nothing. */
    public function test_a_link_past_its_days_is_gone(): void
    {
        $this->api()->postJson("/api/owners/{$this->owner}/email-confirmation")->assertOk();
        $token = $this->tokenSent();
        Tenant::table('owners')->where('owner_id', $this->owner)
            ->update(['email_token_at' => now()->subDays(OwnerEmailService::DAYS + 1)->format('Y-m-d H:i:s')]);

        $this->getJson("/api/owner-email/$token")->assertStatus(410);
        $this->postJson("/api/owner-email/$token/confirm")->assertStatus(410);
        $this->assertNull($this->confirmedAs());
    }

    /** Both public routes are throttled: there is no session to hold a guess down. */
    public function test_the_public_routes_are_throttled(): void
    {
        foreach (range(1, 30) as $try) {
            $this->getJson('/api/owner-email/'.self::NO_TOKEN)->assertNotFound();
        }
        $this->getJson('/api/owner-email/'.self::NO_TOKEN)->assertStatus(429);
    }
}
