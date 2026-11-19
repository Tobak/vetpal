<?php

namespace Tests\Feature\Mail;

use App\Mail\AppointmentRequested;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The practice's notice as a real message: the view rendered with its words
 * in it, and the owner's own reason escaped rather than trusted as HTML.
 */
class AppointmentRequestedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'no-reply@vetpal.net', 'mail.test_to.address' => null]);
    }

    private function mail(string $reason = 'Εμβόλιο', ?string $second = null): AppointmentRequested
    {
        return new AppointmentRequested(clinic: 'Κτηνιατρείο Αθηνών', address: 'vet@example.com', pet: 'Λούνα',
            preferred: '2026-11-24', second: $second, partOfDay: 'morning', urgency: 'asap', reason: $reason);
    }

    /** The one message a test sent, as it went out (.env.testing: nothing leaves a test). */
    private function onlyMessage(): Email
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $this->assertCount(1, $transport->messages());
        $sent = $transport->messages()[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $sent);

        return $sent;
    }

    public function test_it_renders_the_day_the_part_and_the_reason_in_the_clinics_language(): void
    {
        app()->setLocale('el');

        Mail::to('vet@example.com')->locale('el')->send($this->mail(second: '2026-11-26'));

        $body = $this->onlyMessage()->getHtmlBody();
        $this->assertStringContainsString('Λούνα', $body);
        $this->assertStringContainsString('2026-11-24', $body);
        $this->assertStringContainsString('2026-11-26', $body);
        $this->assertStringContainsString('Πρωί (08:00–12:00)', $body);
        $this->assertStringContainsString('Το συντομότερο δυνατό', $body);
        $this->assertStringContainsString('Εμβόλιο', $body);
        // And the line that keeps the range above from being read as an hour.
        $this->assertStringContainsString('δεν επέλεξε ώρα', $body);
    }

    /** The owner typed it, so it is escaped and never rendered as markup. */
    public function test_the_owners_own_words_are_escaped(): void
    {
        Mail::to('vet@example.com')->send($this->mail(reason: '<script>alert(1)</script>'));

        $body = $this->onlyMessage()->getHtmlBody();
        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    /** No reason: nothing is printed for it, not an empty heading. */
    public function test_an_empty_reason_prints_nothing(): void
    {
        app()->setLocale('en');

        Mail::to('vet@example.com')->send($this->mail(reason: ''));

        $this->assertStringNotContainsString('Reason', $this->onlyMessage()->getHtmlBody());
    }

    /**
     * Sent in VetPal's name, not the clinic's: this is the one message here
     * addressed **to** a practice, so nobody is being impersonated.
     */
    public function test_it_comes_from_vetpal_and_not_from_the_clinic(): void
    {
        Mail::to('vet@example.com')->send($this->mail());

        $from = $this->onlyMessage()->getFrom()[0];
        $this->assertSame('no-reply@vetpal.net', $from->getAddress());
        $this->assertNotSame('Κτηνιατρείο Αθηνών', $from->getName());
    }
}
