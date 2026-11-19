<?php

namespace Tests\Feature\Mail;

use App\Mail\ClinicInvitation;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** The invitation as it really goes out: rendered, addressed and in one language. */
class ClinicInvitationTest extends TestCase
{
    private const LINK = 'https://vetpal.net/join/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.from.address' => 'no-reply@vetpal.net']);
    }

    private function send(string $locale = 'en', string $to = 'nurse@example.com'): Email
    {
        Mail::to($to)->locale($locale)->send(
            new ClinicInvitation('Κτηνιατρείο Αθηνών', 'nurse@example.com', self::LINK, 7, 'clinic@example.com'));
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages()->all();
        $sent = end($messages)->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $sent);

        return $sent;
    }

    public function test_it_renders_its_words_and_the_link_twice(): void
    {
        $body = (string) $this->send()->getHtmlBody();

        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $body);
        $this->assertStringContainsString('Hello,', $body);
        // Once as the button, once in full for a reader that shows no buttons.
        $this->assertSame(2, substr_count($body, 'href="'.self::LINK.'"'));
    }

    public function test_it_comes_from_the_clinic_and_is_replied_to_the_clinic(): void
    {
        $sent = $this->send();

        $this->assertSame('no-reply@vetpal.net', $sent->getFrom()[0]->getAddress());
        $this->assertSame('Κτηνιατρείο Αθηνών', $sent->getFrom()[0]->getName());
        $this->assertSame('clinic@example.com', $sent->getReplyTo()[0]->getAddress());
        $this->assertSame('nurse@example.com', $sent->getTo()[0]->getAddress());
    }

    public function test_it_goes_to_one_address_while_that_is_set_and_says_who_it_was_for(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $sent = $this->send();

        $this->assertSame('admin@vetpal.net', $sent->getTo()[0]->getAddress());
        $this->assertCount(1, $sent->getTo());
        $this->assertStringStartsWith('[nurse@example.com] ', $sent->getSubject());
    }

    public function test_the_language_it_is_sent_in_is_the_language_it_is_written_in(): void
    {
        $this->assertStringContainsString('Γεια σας,', (string) $this->send('el')->getHtmlBody());
        $this->assertStringContainsString('Hola:', (string) $this->send('es')->getHtmlBody());
        // The clinic's own name is never translated.
        $this->assertStringContainsString('Κτηνιατρείο Αθηνών', (string) $this->send('it')->getHtmlBody());
    }
}
