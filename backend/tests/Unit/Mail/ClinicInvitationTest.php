<?php

namespace Tests\Unit\Mail;

use App\Mail\ClinicInvitation;
use Illuminate\Mail\Mailables\Address;
use Tests\TestCase;

/**
 * What the «come and work with us» message says, without sending or
 * rendering anything: who is asking, the link, and how long it is good for.
 */
class ClinicInvitationTest extends TestCase
{
    private const LINK = 'https://vetpal.net/join/abc123';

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

    private function mail(): ClinicInvitation
    {
        return new ClinicInvitation('Κτηνιατρείο Αθηνών', 'nurse@example.com', self::LINK, 7, 'clinic@example.com');
    }

    public function test_it_names_the_clinic_that_is_asking_and_carries_the_link(): void
    {
        $words = $this->words('el');
        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0]);
        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['button']);
        $this->assertSame(self::LINK, $words['link']);
        $this->assertSame('Κτηνιατρείο Αθηνών', $words['clinic']);
    }

    /** Nothing of the clinic's records is in it: there is no account yet to show them to. */
    public function test_it_says_nothing_about_the_clinics_records(): void
    {
        $everything = implode(' ', [...$this->words('en')['lines'], $this->words('en')['footer']]);
        foreach (['patient', 'owner', 'appointment'] as $word) {
            $this->assertStringNotContainsString($word.' ', mb_strtolower($everything), "says '$word'");
        }
    }

    /** How long it lasts is in the message: someone reading it late knows to ask for another. */
    public function test_it_says_how_long_the_link_lasts(): void
    {
        $this->assertStringContainsString('7', $this->words('el')['footer']);
        $this->assertStringContainsString('7', $this->words('en')['footer']);
    }

    /** Every word of it is translated; the clinic's name is its own. */
    public function test_it_is_written_in_the_language_it_is_being_sent_in(): void
    {
        $greetings = [];
        foreach (['el', 'es', 'it', 'en'] as $locale) {
            $words = $this->words($locale);
            $greetings[$locale] = $words['greeting'];
            $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $words['lines'][0], $locale);
            $this->assertNotSame('', trim($words['button']), $locale);
            $this->assertNotSame('', trim($words['footer']), $locale);
        }
        // Four languages, four different ways of saying hello.
        $this->assertCount(4, array_unique($greetings));
    }

    public function test_the_subject_says_who_is_asking(): void
    {
        app()->setLocale('en');
        $this->assertSame('Κτηνιατρείο Αθηνών invites you to join them on VetPal',
            (string) $this->mail()->envelope()->subject);
    }

    /** While everything goes to one address, the subject says who it was really for. */
    public function test_the_subject_says_who_it_was_for_while_all_mail_goes_to_one_box(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        app()->setLocale('en');

        $this->assertStringStartsWith('[nurse@example.com] ', (string) $this->mail()->envelope()->subject);
    }

    /** It comes from the clinic and an answer goes back to the clinic, not to us. */
    public function test_it_comes_from_the_clinic_and_is_answered_to_the_clinic(): void
    {
        config(['mail.from.address' => 'no-reply@vetpal.net']);
        $envelope = $this->mail()->envelope();
        $from = $envelope->from;

        $this->assertInstanceOf(Address::class, $from);
        $this->assertSame('no-reply@vetpal.net', $from->address);
        $this->assertSame('Κτηνιατρείο Αθηνών', $from->name);
        $this->assertSame('clinic@example.com', $envelope->replyTo[0]->address ?? null);
    }
}
