<?php

namespace Tests\Feature\Mail;

use App\Mail\OwnerNotice;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The same message as a real one: the view rendered, the envelope addressed,
 * and the whole of it built in the language it is being sent in.
 */
class OwnerNoticeTest extends TestCase
{
    private object $row;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'no-reply@vetpal.net']);
        $this->row = (object) ['owner' => 'Μαρία Παπαδοπούλου', 'patient' => 'Λούνα',
            'detail' => 'Εμβόλιο λύσσας', 'due_at' => '2026-11-02 11:00:00',
            'owner_email' => 'maria@example.com'];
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

    /** Everything it says is in the page, and nothing of ours is left showing. */
    public function test_it_renders_what_it_says(): void
    {
        app()->setLocale('el');
        $mail = new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών');
        $html = $mail->render();
        foreach ($mail->words()['lines'] as $line) {
            $this->assertStringContainsString($line, $html);
        }
        $this->assertStringContainsString('Μαρία Παπαδοπούλου', $html);
        $this->assertStringContainsString('Με εκτίμηση,', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    /**
     * From the no-reply box the clinic actually sends through, but under the
     * clinic's own name — and an answer goes to the clinic, not to the box.
     */
    public function test_it_comes_from_the_clinic_and_is_answered_to_the_clinic(): void
    {
        $from = (new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών', 'clinic@example.com'))->envelope()->from;
        $this->assertInstanceOf(Address::class, $from);
        $this->assertSame('no-reply@vetpal.net', $from->address);
        $this->assertSame('Κτηνιατρείο Αθηνών', $from->name);
        $this->assertSame('clinic@example.com',
            (new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών', 'clinic@example.com'))->envelope()->replyTo[0]->address);

        // A clinic without an address of its own is simply not replied to.
        $plain = (new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών'))->envelope();
        $this->assertSame([], $plain->replyTo);
    }

    /**
     * While this is being developed nothing reaches an owner: every message
     * goes to the one address instead, with the address it was really for in
     * front of the subject, since Laravel replaces the recipient outright.
     */
    public function test_everything_goes_to_one_address_while_it_is_being_developed(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        app()->setLocale('el');
        Mail::to('maria@example.com')->send(new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών'));

        $sent = $this->onlyMessage();
        $this->assertSame(['admin@vetpal.net'], array_map(fn ($a) => $a->getAddress(), $sent->getTo()));
        $this->assertSame('[maria@example.com] Ραντεβού για Λούνα στις 2 Νοεμβρίου 2026', $sent->getSubject());

        // Cleared, it is the owner's own message again, addressed to them.
        config(['mail.test_to.address' => null]);
        $this->assertStringStartsWith('Ραντεβού',
            (string) (new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών'))->envelope()->subject);
    }

    /** Sent in a language, it is built in that one: subject and body both. */
    public function test_the_language_it_is_sent_in_is_the_one_it_is_written_in(): void
    {
        app()->setLocale('el'); // the request's language is not the one asked for here
        Mail::to('maria@example.com')->locale('es')
            ->send(new OwnerNotice('appointment', $this->row, 'Κτηνιατρείο Αθηνών'));

        $sent = $this->onlyMessage();
        $this->assertSame('Cita de Λούνα el 2 de noviembre de 2026', $sent->getSubject());
        $this->assertSame('maria@example.com', $sent->getTo()[0]->getAddress());
        $this->assertStringContainsString('a las 11:00', (string) $sent->getHtmlBody());
        $this->assertSame('el', app()->getLocale()); // and the request's own language is put back
    }
}
