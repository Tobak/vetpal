<?php

namespace Tests\Unit\Mail;

use App\Mail\OwnerEmailConfirmation;
use Tests\TestCase;

/**
 * What the «is this your address?» message says, without sending or rendering
 * anything: the question, the link, and how long it is good for.
 */
class OwnerEmailConfirmationTest extends TestCase
{
    private const LINK = 'https://vetpal.net/confirm-email/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.test_to.address' => null]);
    }

    private function words(string $locale): array
    {
        app()->setLocale($locale);

        return $this->mail()->words();
    }

    private function mail(): OwnerEmailConfirmation
    {
        return new OwnerEmailConfirmation('Μαρία Παπαδοπούλου', 'Κτηνιατρείο Αθηνών',
            'maria@example.com', self::LINK, 7, 'clinic@example.com');
    }

    public function test_it_asks_the_owner_about_their_own_address_and_names_the_clinic(): void
    {
        $words = $this->words('el');
        $this->assertStringContainsString('Μαρία Παπαδοπούλου', $words['greeting']);
        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0]);
        $this->assertStringContainsString('maria@example.com', $words['lines'][1]);
        $this->assertSame(self::LINK, $words['link']);
        $this->assertSame('Κτηνιατρείο Αθηνών', $words['clinic']);
    }

    /** How long it lasts is in the message: an owner reading it late knows to ask for another. */
    public function test_it_says_how_long_the_link_lasts(): void
    {
        $this->assertStringContainsString('7', $this->words('el')['footer']);
        $this->assertStringContainsString('7', $this->words('en')['footer']);
    }

    /** Every word of it is translated; the owner's name and the clinic's are their own. */
    public function test_it_is_written_in_the_language_it_is_being_sent_in(): void
    {
        foreach (['el' => 'Αγαπητέ', 'es' => 'Estimad', 'it' => 'Gentile', 'en' => 'Dear'] as $locale => $written) {
            $words = $this->words($locale);
            $this->assertStringContainsString($written, $words['greeting'], $locale);
            $this->assertStringContainsString('Μαρία Παπαδοπούλου', $words['greeting'], $locale);
            $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0], $locale);
            $this->assertNotSame('', trim($words['button']), $locale);
        }

        app()->setLocale('el');
        $this->assertSame('Είναι αυτό το email σας;', (string) $this->mail()->envelope()->subject);
    }
}
