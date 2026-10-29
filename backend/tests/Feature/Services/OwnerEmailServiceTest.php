<?php

namespace Tests\Feature\Services;

use App\Events\RecordSaved;
use App\Exceptions\RecordException;
use App\Services\OwnerEmailService;
use App\Services\RecordService;
use App\Support\Notifiable;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The whole way round, against the real database: an owner is saved with an
 * address, the link goes out, the owner follows it, and the address is
 * confirmed — once, and only the address the link was sent for.
 *
 * The messages are read off the transport rather than through Mail::fake,
 * because what is being checked is the link inside them (.env.testing keeps
 * them in an array, so nothing leaves a test).
 */
class OwnerEmailServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private OwnerEmailService $emails;

    private RecordService $records;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->seedClinic();
        $this->emails = app(OwnerEmailService::class);
        $this->records = app(RecordService::class);
    }

    /** An owner saved the way the app saves one, which is what sets the link off. */
    private function save(array $values): string
    {
        return $this->records->create('owners', $values)['id'];
    }

    private function row(string $ownerId): array
    {
        return (array) Tenant::table('owners')->where('owner_id', $ownerId)->first();
    }

    /** Everything sent so far. @return list<Email> */
    private function sent(): array
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return array_map(function ($message) {
            $sent = $message->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $sent);

            return $sent;
        }, $transport->messages()->all());
    }

    /** The token out of the last message, as the owner has it in their mail. */
    private function tokenSent(): string
    {
        $sent = $this->sent();
        $this->assertNotEmpty($sent, 'nothing was sent');
        $html = (string) end($sent)->getHtmlBody();
        $this->assertSame(1, preg_match('~https://vetpal\.net/confirm-email/([0-9a-f]{64})~', $html, $m), $html);

        return $m[1];
    }

    public function test_a_saved_address_is_unconfirmed_and_gets_its_link(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);

        $row = $this->row($owner);
        $this->assertNull($row['email_confirmed_as']);
        $this->assertSame('maria@example.com', $row['email_token_for']);
        $this->assertNotNull($row['email_token_at']);
        $this->assertCount(1, $this->sent());
        // Only the hash is kept: the token itself is in the message and nowhere else.
        $this->assertSame(hash('sha256', $this->tokenSent()), $row['email_token']);
        $this->assertSame(['maria@example.com'], array_map(fn ($a) => $a->getAddress(), $this->sent()[0]->getTo()));
    }

    /** The owner follows it: confirmed, and the link is spent. */
    public function test_following_the_link_confirms_the_address_once(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $token = $this->tokenSent();

        $done = $this->emails->confirm($token);
        $this->assertTrue($done['confirmed']);
        $this->assertSame('maria@example.com', $done['email']);
        $this->assertSame($this->user->name, $done['clinic']);

        $row = $this->row($owner);
        $this->assertSame('maria@example.com', $row['email_confirmed_as']);
        $this->assertNull($row['email_token']);
        $this->assertTrue(Notifiable::byEmail($row['email'], $row['email_confirmed_as']));

        // Once: a second click has nothing left to spend.
        $this->expectException(RecordException::class);
        $this->emails->confirm($token);
    }

    /**
     * Changing the address makes it unconfirmed again by itself — there is no
     * flag to clear, the row simply no longer holds the address that was
     * confirmed — and the new one gets a link of its own.
     */
    public function test_changing_the_address_unconfirms_it_and_asks_again(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $this->emails->confirm($this->tokenSent());

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@work.example.com']);

        $row = $this->row($owner);
        $this->assertSame('maria@example.com', $row['email_confirmed_as']); // what she did confirm, still true
        $this->assertFalse(Notifiable::byEmail($row['email'], $row['email_confirmed_as']));
        $this->assertSame('maria@work.example.com', $row['email_token_for']);
        $this->assertCount(2, $this->sent());

        // And the new address is confirmed by its own link.
        $this->emails->confirm($this->tokenSent());
        $this->assertSame('maria@work.example.com', $this->row($owner)['email_confirmed_as']);
    }

    /** Putting a confirmed address back is confirmed again: that address did confirm. */
    public function test_an_address_that_was_confirmed_is_confirmed_again_when_it_comes_back(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $this->emails->confirm($this->tokenSent());
        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@work.example.com']);

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);

        $row = $this->row($owner);
        $this->assertTrue(Notifiable::byEmail($row['email'], $row['email_confirmed_as']));
        // And nothing is asked about it: it is already hers.
        $this->assertCount(2, $this->sent());
    }

    /**
     * A link is for the address it was sent to, and nothing else: changing the
     * email through the form takes the old link with it, since the new address
     * is sent one of its own.
     */
    public function test_changing_the_address_takes_the_old_link_with_it(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $token = $this->tokenSent();
        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@work.example.com']);

        try {
            $this->emails->confirm($token);
            $this->fail('the old link confirmed the new address');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertNull($this->row($owner)['email_confirmed_as']);
    }

    /**
     * And where the address changed with no new link sent — an import, which
     * writes to nobody — the link that is still out confirms nothing either:
     * it was sent to an address the record no longer has.
     */
    public function test_a_link_does_not_confirm_an_address_it_was_not_sent_to(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $token = $this->tokenSent();
        Tenant::table('owners')->where('owner_id', $owner)->update(['email' => 'maria@work.example.com']);

        try {
            $this->emails->confirm($token);
            $this->fail('a link confirmed an address it was never sent to');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertNull($this->row($owner)['email_confirmed_as']);
    }

    /** Saving the owner again doesn't write to them again: there is a live link out for the address. */
    public function test_saving_the_owner_again_sends_nothing_new(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $token = $this->tokenSent();

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'phone' => '6900000001']);

        $this->assertCount(1, $this->sent());
        $this->assertSame(hash('sha256', $token), $this->row($owner)['email_token']); // still the same link
    }

    /** An owner saved with no address is written to about nothing. */
    public function test_an_owner_without_an_address_is_not_written_to(): void
    {
        $this->save(['name' => 'Γιώργος Χωρίς Email']);

        $this->assertCount(0, $this->sent());
    }

    /** «Send the link again» always sends a fresh one, and the one before it stops working. */
    public function test_sending_the_link_again_replaces_it(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $first = $this->tokenSent();

        $this->emails->send($owner);
        $second = $this->tokenSent();

        $this->assertNotSame($first, $second);
        $this->assertCount(2, $this->sent());
        try {
            $this->emails->confirm($first);
            $this->fail('the replaced link still worked');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertTrue($this->emails->confirm($second)['confirmed']);
    }

    /** A confirmed address is not asked about again, however often the card is opened. */
    public function test_a_confirmed_address_is_never_asked_about_again(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $this->emails->confirm($this->tokenSent());

        $this->expectExceptionMessage('This address is confirmed already.');
        $this->emails->send($owner);
    }

    /** It is the clinic's own message: their name on it, their address answered to, their language. */
    public function test_the_message_is_the_clinic_s_own(): void
    {
        $this->user->forceFill(['locale' => 'el'])->save();

        $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);

        $sent = $this->sent()[0];
        $this->assertSame('Είναι αυτό το email σας;', $sent->getSubject());
        $this->assertSame($this->user->name, $sent->getFrom()[0]->getName());
        $this->assertSame($this->user->email, $sent->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString($this->user->name, (string) $sent->getHtmlBody());
    }

    /** An import brings a whole client list: unconfirmed, and nobody is written to. */
    public function test_an_imported_owner_is_unconfirmed_and_written_to_by_nobody(): void
    {
        $owner = $this->create('owners', ['name' => 'Εισαγωγή', 'email' => 'imported@example.com'])->owner_id;
        event(new RecordSaved('owners', $owner, [], true));

        $this->assertCount(0, $this->sent());
        $this->assertNull($this->row($owner)['email_confirmed_as']);
        // And the clinic can still send the link itself, from the owner's card.
        $this->emails->send($owner);
        $this->assertCount(1, $this->sent());
    }
}
