<?php

namespace Tests\Feature\Mail;

use App\Mail\OwnerMessage;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The clinic's own message as a real one: the view rendered with its words in
 * it, the clinic's text escaped rather than trusted as HTML, and the envelope
 * addressed like the rest of an owner's post.
 */
class OwnerMessageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'no-reply@vetpal.net', 'mail.test_to.address' => null]);
    }

    private function mail(string $heading = 'Κλειστά τη Δευτέρα', string $body = "Αγαπητή Μαρία,\nκλειστά τη Δευτέρα."): OwnerMessage
    {
        return new OwnerMessage('Κτηνιατρείο Αθηνών', 'maria@example.com', $heading, $body, 'clinic@example.com');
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

    /** Both the clinic's lines are in the page, and so is our line under them. */
    public function test_it_renders_the_clinic_s_own_words(): void
    {
        app()->setLocale('el');
        $mail = $this->mail();
        $html = $mail->render();

        foreach ($mail->words()['lines'] as $line) {
            $this->assertStringContainsString($line, $html);
        }
        $this->assertStringContainsString($mail->words()['footer'], $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    /**
     * Each line the clinic typed arrives as its own paragraph — the whole
     * reason the body is handed over line by line rather than as one string.
     */
    public function test_each_line_arrives_as_its_own_paragraph(): void
    {
        $html = $this->mail(body: "first line\nsecond line")->render();

        $this->assertMatchesRegularExpression('~first line\s*</p>~', $html);
        $this->assertMatchesRegularExpression('~<p[^>]*>\s*second line~', $html);
    }

    /**
     * The clinic's text is text, not markup: a message that happens to
     * contain a tag arrives showing that tag, and nothing of it is rendered.
     */
    public function test_the_clinic_s_text_is_escaped_rather_than_rendered(): void
    {
        $html = $this->mail(body: '<script>alert(1)</script> and <b>bold</b>')->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    /** From the clinic, answered to the clinic, with the clinic's own subject. */
    public function test_it_goes_out_from_the_clinic_with_the_clinic_s_subject(): void
    {
        Mail::to('maria@example.com')->locale('el')->send($this->mail());

        $sent = $this->onlyMessage();
        $this->assertSame('Κλειστά τη Δευτέρα', $sent->getSubject());
        $this->assertSame('maria@example.com', $sent->getTo()[0]->getAddress());
        $this->assertSame('no-reply@vetpal.net', $sent->getFrom()[0]->getAddress());
        $this->assertSame('Κτηνιατρείο Αθηνών', $sent->getFrom()[0]->getName());
        $this->assertSame('clinic@example.com', $sent->getReplyTo()[0]->getAddress());
    }

    /**
     * While this is being developed nothing reaches an owner: it goes to the
     * one address with the address it was really for in front of the subject.
     */
    public function test_it_goes_to_one_address_while_it_is_being_developed(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        Mail::to('maria@example.com')->locale('el')->send($this->mail());

        $sent = $this->onlyMessage();
        $this->assertSame(['admin@vetpal.net'], array_map(fn ($a) => $a->getAddress(), $sent->getTo()));
        $this->assertSame('[maria@example.com] Κλειστά τη Δευτέρα', $sent->getSubject());
    }

    /**
     * Sent in a language, our one line is built in that one — and the
     * clinic's own words are untouched by it, as they are by everything.
     */
    public function test_only_our_own_line_follows_the_language(): void
    {
        app()->setLocale('el'); // the request's language is not the one asked for here
        Mail::to('maria@example.com')->locale('it')->send($this->mail());

        $body = (string) $this->onlyMessage()->getHtmlBody();
        $this->assertStringContainsString('cliente di Κτηνιατρείο Αθηνών', $body);
        $this->assertStringContainsString('Αγαπητή Μαρία,', $body);
        $this->assertSame('el', app()->getLocale()); // and the request's own language is put back
    }
}
