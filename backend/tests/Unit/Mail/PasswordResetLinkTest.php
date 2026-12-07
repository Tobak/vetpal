<?php

namespace Tests\Unit\Mail;

use App\Mail\PasswordResetLink;
use Illuminate\Mail\Mailables\Address;
use Tests\TestCase;

/** The message that lets a clinic's person choose a new password, without sending or rendering anything. */
class PasswordResetLinkTest extends TestCase
{
    private const LINK = 'https://vetpal.net/reset-password/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.test_to.address' => null]);
    }

    private function words(string $locale): array
    {
        app()->setLocale($locale);

        return (new PasswordResetLink('vet@example.com', self::LINK, 60))->words();
    }

    public function test_it_carries_the_link_and_how_long_it_works(): void
    {
        $words = $this->words('en');

        $this->assertSame(self::LINK, $words['link']);
        $this->assertStringContainsString('new password', $words['lines'][0]);
        $this->assertSame('Choose a new password', $words['button']);
        $this->assertStringContainsString('60 minutes', $words['footer']);
    }

    /** A clinic that signed itself up: its first password, so it is welcomed rather than told somebody asked. */
    public function test_the_welcome_is_a_first_password_not_a_forgotten_one(): void
    {
        app()->setLocale('en');
        $mail = new PasswordResetLink('vet@example.com', self::LINK.'?welcome=1', 60, welcome: true);
        $words = $mail->words();

        $this->assertSame('Welcome to VetPal', (string) $mail->envelope()->subject);
        $this->assertSame(self::LINK.'?welcome=1', $words['link']);
        $this->assertStringContainsString('choose its password', $words['lines'][0]);
        $this->assertSame('Choose your password', $words['button']);
        $this->assertStringContainsString('60 minutes', $words['footer']);
        app()->setLocale('el');
        $this->assertStringContainsString('60 λεπτά', $mail->words()['footer']);
    }

    public function test_it_is_written_in_the_language_asked_for(): void
    {
        $this->assertStringContainsString('60 λεπτά', $this->words('el')['footer']);
        $this->assertStringContainsString('60 minutos', $this->words('es')['footer']);
        $this->assertStringContainsString('60 minuti', $this->words('it')['footer']);
    }

    public function test_the_subject_says_which_address_it_was_for_while_everything_goes_to_one(): void
    {
        app()->setLocale('en');
        $mail = new PasswordResetLink('vet@example.com', self::LINK, 60);

        $this->assertSame('Your VetPal password', (string) $mail->envelope()->subject);

        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $this->assertStringStartsWith('[vet@example.com] ', (string) $mail->envelope()->subject);
    }

    public function test_it_comes_from_vetpal_itself(): void
    {
        $from = (new PasswordResetLink('vet@example.com', self::LINK, 60))->envelope()->from;

        $this->assertInstanceOf(Address::class, $from);
        $this->assertSame((string) config('mail.from.address'), $from->address);
        $this->assertSame((string) config('app.name'), $from->name);
    }
}
