<?php

namespace Tests\Unit\Mail;

use App\Mail\PortalPasswordLink;
use Illuminate\Mail\Mailables\Address;
use Tests\TestCase;

/**
 * The message that lets an animal's owner set a password for the portal,
 * without sending or rendering anything.
 *
 * The thing it must not do is name a clinic: an address may be listed by
 * several practices, and saying which would tell whoever reads the mailbox
 * who the owner's vets are.
 */
class PortalPasswordLinkTest extends TestCase
{
    private const LINK = 'https://vetpal.net/portal/password/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.test_to.address' => null]);
    }

    private function words(string $locale, bool $exists = false): array
    {
        app()->setLocale($locale);

        return (new PortalPasswordLink('maria@example.com', self::LINK, 7, $exists))->words();
    }

    public function test_a_first_password_says_what_the_portal_is_for(): void
    {
        $words = $this->words('en');

        $this->assertSame(self::LINK, $words['link']);
        $this->assertStringContainsString('your animals', $words['lines'][0]);
        $this->assertStringContainsString('appointments', $words['lines'][1]);
        $this->assertSame('Choose a password', $words['button']);
        $this->assertStringContainsString('7 days', $words['footer']);
    }

    public function test_a_forgotten_password_reads_differently(): void
    {
        $words = $this->words('en', exists: true);

        $this->assertCount(1, $words['lines']);
        $this->assertStringContainsString('new password', $words['lines'][0]);
        $this->assertSame('Choose a new password', $words['button']);
    }

    public function test_it_names_no_clinic_and_no_animal(): void
    {
        foreach (['en', 'el', 'es', 'it'] as $locale) {
            foreach ([false, true] as $exists) {
                $words = $this->words($locale, $exists);
                $all = implode(' ', [...$words['lines'], $words['greeting'], $words['button'], $words['footer']]);
                foreach (['Κτηνιατρείο', 'clinic@', 'Λούνα'] as $name) {
                    $this->assertStringNotContainsString($name, $all);
                }
            }
        }
    }

    public function test_it_is_written_in_the_language_asked_for(): void
    {
        $this->assertStringContainsString('Επιλογή κωδικ', $this->words('el')['button']);
        $this->assertStringContainsString('contraseña', $this->words('es')['button']);
        $this->assertStringContainsString('password', $this->words('it')['button']);
    }

    public function test_the_subject_says_which_address_it_was_for_while_everything_goes_to_one(): void
    {
        app()->setLocale('en');
        $mail = new PortalPasswordLink('maria@example.com', self::LINK, 7);

        $this->assertStringNotContainsString('[', (string) $mail->envelope()->subject);

        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $this->assertStringStartsWith('[maria@example.com] ', (string) $mail->envelope()->subject);
    }

    public function test_it_comes_from_vetpal_itself(): void
    {
        app()->setLocale('en');
        $envelope = (new PortalPasswordLink('maria@example.com', self::LINK, 7))->envelope();

        $from = $envelope->from;
        $this->assertInstanceOf(Address::class, $from);
        $this->assertSame((string) config('mail.from.address'), $from->address);
        $this->assertSame((string) config('app.name'), $from->name);
        // No clinic to reply to: there may be several, and naming one would say too much.
        $this->assertSame([], $envelope->replyTo);
    }
}
