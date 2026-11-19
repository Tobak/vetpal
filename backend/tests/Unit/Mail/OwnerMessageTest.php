<?php

namespace Tests\Unit\Mail;

use App\Mail\OwnerMessage;
use Illuminate\Mail\Mailables\Address;
use Tests\TestCase;

/**
 * What a message the clinic wrote itself says, without sending or rendering
 * anything — which is mostly a question of what VetPal does **not** put in
 * it: the clinic's own subject and words, and our one line under them.
 */
class OwnerMessageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'no-reply@vetpal.net', 'mail.test_to.address' => null]);
    }

    private function mail(string $heading = 'Κλειστά τη Δευτέρα', string $body = 'Αγαπητή Μαρία,'): OwnerMessage
    {
        return new OwnerMessage('Κτηνιατρείο Αθηνών', 'maria@example.com', $heading, $body, 'clinic@example.com');
    }

    /** The clinic's subject is the subject, word for word and in no language of ours. */
    public function test_the_subject_is_the_clinic_s_own(): void
    {
        foreach (['el', 'en', 'es', 'it'] as $locale) {
            app()->setLocale($locale);
            $this->assertSame('Κλειστά τη Δευτέρα', (string) $this->mail()->envelope()->subject, $locale);
        }
    }

    /**
     * And the body is the clinic's own: no greeting of ours over the one they
     * wrote, no «Kind regards» under a sign-off they have already written.
     */
    public function test_nothing_is_added_to_what_the_clinic_wrote(): void
    {
        app()->setLocale('el');
        $words = $this->mail(body: "Αγαπητή Μαρία,\nτο ιατρείο θα είναι κλειστό.\n\nΦιλικά, Νίκος")->words();

        $this->assertSame(['Αγαπητή Μαρία,', 'το ιατρείο θα είναι κλειστό.', 'Φιλικά, Νίκος'], $words['lines']);
        $this->assertArrayNotHasKey('greeting', $words);
        $this->assertArrayNotHasKey('regards', $words);
    }

    /**
     * Every line the clinic typed is a paragraph of its own: Markdown makes
     * nothing of a single line break, so a message would otherwise arrive as
     * one block however it was written. Blank lines are spacing the
     * paragraphs now carry themselves.
     */
    public function test_the_clinic_s_line_breaks_are_kept(): void
    {
        $this->assertSame(['one', 'two', 'three'], $this->mail(body: "one\r\ntwo\n\n\nthree")->words()['lines']);
        $this->assertSame(['one'], $this->mail(body: "  one  \n   \n")->words()['lines']);
    }

    /** The one line that is ours is translated, and names the clinic rather than a pet. */
    public function test_the_only_line_of_ours_says_why_it_arrived(): void
    {
        foreach (['el' => 'πελάτης', 'es' => 'cliente', 'it' => 'cliente', 'en' => 'client'] as $locale => $written) {
            app()->setLocale($locale);
            $footer = $this->mail()->words()['footer'];
            $this->assertStringContainsString($written, $footer, $locale);
            $this->assertStringContainsString('Κτηνιατρείο Αθηνών', $footer, $locale);
        }
    }

    /** From the no-reply box under the clinic's name, answered to the clinic itself. */
    public function test_it_comes_from_the_clinic_and_is_answered_to_the_clinic(): void
    {
        $envelope = $this->mail()->envelope();
        $this->assertInstanceOf(Address::class, $envelope->from);
        $this->assertSame('no-reply@vetpal.net', $envelope->from->address);
        $this->assertSame('Κτηνιατρείο Αθηνών', $envelope->from->name);
        $this->assertSame('clinic@example.com', $envelope->replyTo[0]->address);

        // A clinic with no address of its own is simply not replied to.
        $bare = new OwnerMessage('Κτηνιατρείο Αθηνών', 'maria@example.com', 'Θέμα', 'Κείμενο');
        $this->assertSame([], $bare->envelope()->replyTo);
    }

    /** While everything goes to one address, the subject still says who it was for. */
    public function test_the_subject_names_the_address_it_was_really_for(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);

        $this->assertSame('[maria@example.com] Κλειστά τη Δευτέρα', (string) $this->mail()->envelope()->subject);
    }
}
