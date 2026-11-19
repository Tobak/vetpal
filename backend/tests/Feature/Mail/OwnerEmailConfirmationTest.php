<?php

namespace Tests\Feature\Mail;

use App\Mail\OwnerEmailConfirmation;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The confirmation message as a real one: the view rendered, the link in it
 * where the owner can press it, and the envelope addressed like the rest of
 * an owner's post — from the clinic, answered to the clinic.
 */
class OwnerEmailConfirmationTest extends TestCase
{
    private const LINK = 'https://vetpal.net/confirm-email/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'no-reply@vetpal.net', 'mail.test_to.address' => null]);
    }

    private function mail(string $answerTo = 'clinic@example.com'): OwnerEmailConfirmation
    {
        return new OwnerEmailConfirmation('Μαρία Παπαδοπούλου', 'Κτηνιατρείο Αθηνών',
            'maria@example.com', self::LINK, 7, $answerTo);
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

    /** Everything it says is in the page, the link twice over — as a button and in full. */
    public function test_it_renders_what_it_says_and_the_link_itself(): void
    {
        app()->setLocale('el');
        $mail = $this->mail();
        $html = $mail->render();
        foreach ($mail->words()['lines'] as $line) {
            $this->assertStringContainsString($line, $html);
        }
        $this->assertStringContainsString('Μαρία Παπαδοπούλου', $html);
        $this->assertStringContainsString('Επιβεβαίωση του email μου', $html);
        // The button, and the same address written out for a reader that shows none.
        $this->assertSame(2, substr_count($html, 'href="'.self::LINK.'"'));
        $this->assertStringContainsString(self::LINK.'</a>', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    /** From the no-reply box under the clinic's name, and answered to the clinic itself. */
    public function test_it_comes_from_the_clinic_and_is_answered_to_the_clinic(): void
    {
        $envelope = $this->mail()->envelope();
        $this->assertInstanceOf(Address::class, $envelope->from);
        $this->assertSame('no-reply@vetpal.net', $envelope->from->address);
        $this->assertSame('Κτηνιατρείο Αθηνών', $envelope->from->name);
        $this->assertSame('clinic@example.com', $envelope->replyTo[0]->address);

        // A clinic without an address of its own is simply not replied to.
        $this->assertSame([], $this->mail('')->envelope()->replyTo);
    }

    /**
     * While this is being developed nothing reaches an owner: the message goes
     * to the one address, with the address it was really for in front of the
     * subject — so a mailbox of them can still be told apart.
     */
    public function test_it_goes_to_one_address_while_it_is_being_developed(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        app()->setLocale('el');
        Mail::to('maria@example.com')->send($this->mail());

        $sent = $this->onlyMessage();
        $this->assertSame(['admin@vetpal.net'], array_map(fn ($a) => $a->getAddress(), $sent->getTo()));
        $this->assertSame('[maria@example.com] Είναι αυτό το email σας;', $sent->getSubject());
        // The link is still the owner's own, whoever the message was sent to.
        $this->assertStringContainsString(self::LINK, (string) $sent->getHtmlBody());
    }

    /** Sent in a language, it is built in that one: subject and body both. */
    public function test_the_language_it_is_sent_in_is_the_one_it_is_written_in(): void
    {
        app()->setLocale('el'); // the request's language is not the one asked for here
        Mail::to('maria@example.com')->locale('it')->send($this->mail());

        $sent = $this->onlyMessage();
        $this->assertSame('È questo il suo indirizzo email?', $sent->getSubject());
        $this->assertSame('maria@example.com', $sent->getTo()[0]->getAddress());
        $this->assertStringContainsString('Gentile Μαρία Παπαδοπούλου', (string) $sent->getHtmlBody());
        $this->assertSame('el', app()->getLocale()); // and the request's own language is put back
    }
}
