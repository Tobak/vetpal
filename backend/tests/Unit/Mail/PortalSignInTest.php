<?php

namespace Tests\Unit\Mail;

use App\Mail\PortalSignIn;
use Illuminate\Mail\Mailables\Address;
use Tests\TestCase;

/**
 * What an owner who already reads the portal is told when they confirm an
 * address: that it is confirmed, and where their animals are. The thing it
 * must not carry is a one-time link — they asked for no password.
 */
class PortalSignInTest extends TestCase
{
    private const LINK = 'https://vetpal.net/portal';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.test_to.address' => null]);
    }

    private function words(string $locale): array
    {
        app()->setLocale($locale);

        return (new PortalSignIn('maria@example.com', self::LINK))->words();
    }

    public function test_it_says_the_address_is_confirmed_and_where_to_read(): void
    {
        $words = $this->words('en');

        $this->assertSame(self::LINK, $words['link']);
        $this->assertStringContainsString('your vet now has an address', $words['lines'][0]);
        $this->assertStringContainsString('VetPal', $words['lines'][1]);
        $this->assertStringContainsString('Read my', $words['button']);
    }

    /** No token: nothing here is spent, and nobody asked for a password. */
    public function test_it_carries_no_one_time_link(): void
    {
        foreach (['en', 'el', 'es', 'it'] as $locale) {
            $words = $this->words($locale);
            $this->assertSame(self::LINK, $words['link']);
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $words['link']);
            $all = implode(' ', [...$words['lines'], $words['button'], $words['footer']]);
            foreach (['password/', 'reset'] as $wrong) {
                $this->assertStringNotContainsString($wrong, $all, $locale);
            }
        }
    }

    public function test_it_names_no_clinic(): void
    {
        foreach (['en', 'el', 'es', 'it'] as $locale) {
            $words = $this->words($locale);
            $all = implode(' ', [...$words['lines'], $words['greeting'], $words['button'], $words['footer']]);
            foreach (['Κτηνιατρείο', 'clinic@', 'Λούνα'] as $name) {
                $this->assertStringNotContainsString($name, $all, $locale);
            }
        }
    }

    public function test_it_is_written_in_the_language_asked_for(): void
    {
        $this->assertStringContainsString('ζώων μου', $this->words('el')['button']);
        $this->assertStringContainsString('fichas', $this->words('es')['button']);
        $this->assertStringContainsString('schede', $this->words('it')['button']);
    }

    public function test_the_subject_says_which_address_it_was_for_while_everything_goes_to_one(): void
    {
        app()->setLocale('en');
        $mail = new PortalSignIn('maria@example.com', self::LINK);

        $this->assertSame('Your email address is confirmed', (string) $mail->envelope()->subject);

        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $this->assertStringStartsWith('[maria@example.com] ', (string) $mail->envelope()->subject);
    }

    public function test_it_comes_from_vetpal_itself(): void
    {
        app()->setLocale('en');
        $envelope = (new PortalSignIn('maria@example.com', self::LINK))->envelope();

        $from = $envelope->from;
        $this->assertInstanceOf(Address::class, $from);
        $this->assertSame((string) config('mail.from.address'), $from->address);
        $this->assertSame([], $envelope->replyTo);
    }
}
