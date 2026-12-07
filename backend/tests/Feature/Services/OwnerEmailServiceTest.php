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
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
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

    /**
     * The messages carrying a confirmation link. Not every message is one:
     * confirming an address also offers the owner the portal
     * (App\Services\PortalAuthService::offerThePortal), so what these tests
     * count and read is this kind alone.
     *
     * @return list<string> the token in each, oldest first
     */
    private function confirmations(): array
    {
        $tokens = [];
        foreach ($this->sent() as $message) {
            if (preg_match('~https://vetpal\.net/confirm-email/([0-9a-f]{64})~', (string) $message->getHtmlBody(), $m) === 1) {
                $tokens[] = $m[1];
            }
        }

        return $tokens;
    }

    /** The token out of the last confirmation, as the owner has it in their mail. */
    private function tokenSent(): string
    {
        $tokens = $this->confirmations();
        $this->assertNotEmpty($tokens, 'no confirmation link was sent');

        return (string) end($tokens);
    }

    /** The links offering the owners' portal, which confirming an address sends. @return list<string> */
    private function portalOffers(): array
    {
        $links = [];
        foreach ($this->sent() as $message) {
            if (preg_match('~https://vetpal\.net/portal/password/([0-9a-f]{64})~', (string) $message->getHtmlBody(), $m) === 1) {
                $links[] = $m[1];
            }
        }

        return $links;
    }

    /* ------------------------------ confirming offers the owners' portal */

    /**
     * The owner has just proved they read mail at an address a clinic lists,
     * which is the whole of what the portal asks of anybody — so the way in
     * goes out by itself rather than waiting to be discovered.
     */
    public function test_confirming_an_address_sends_the_owner_the_portal_as_well(): void
    {
        $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $this->assertSame([], $this->portalOffers(), 'nothing before they have answered');

        $this->emails->confirm($this->tokenSent());

        $this->assertCount(1, $this->portalOffers());
        $offer = $this->sent()[1];
        $this->assertSame(['maria@example.com'], array_map(fn ($a) => $a->getAddress(), $offer->getTo()));
        // The link it carries is a live one: its hash is the row's.
        $this->assertDatabaseHas('portal_links', ['email' => 'maria@example.com',
            'token' => hash('sha256', $this->portalOffers()[0])]);
    }

    /**
     * An owner who already reads the portal is told where to read rather than
     * sent a one-time link: that message is the forgotten-password one, and
     * «somebody asked for a new password» is an alarming thing to receive for
     * having confirmed an address.
     */
    public function test_an_owner_who_already_has_a_portal_account_is_told_where_to_read(): void
    {
        $this->portalUser('maria@example.com');
        $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);

        $this->emails->confirm($this->tokenSent());

        $this->assertSame([], $this->portalOffers(), 'no password link');
        $this->assertCount(2, $this->sent(), 'the confirmation, and a word about the portal');
        $sent = $this->sent()[1];
        $this->assertSame('Your email address is confirmed', $sent->getSubject());
        $this->assertStringContainsString('https://vetpal.net/portal', (string) $sent->getHtmlBody());
        $this->assertSame(['maria@example.com'], array_map(fn ($a) => $a->getAddress(), $sent->getTo()));
    }

    /**
     * The clinic has said not to invite this owner (owners.portal_invite):
     * the address is confirmed all the same, and nothing about the portal
     * goes — neither a link nor the word to an owner who has an account.
     */
    public function test_an_owner_the_clinic_does_not_invite_is_sent_nothing_about_the_portal(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'portal_invite' => 'no']);

        $this->assertTrue($this->emails->confirm($this->tokenSent())['confirmed']);

        $this->assertSame('maria@example.com', $this->row($owner)['email_confirmed_as']);
        $this->assertSame([], $this->portalOffers());
        $this->assertCount(1, $this->sent(), 'the confirmation link alone');
    }

    /**
     * And not when the address changes either: a new address is a new
     * confirmation, and confirming it invites nobody the card says not to —
     * whether «No» was there from the start or chosen in the same save as the
     * new address.
     */
    public function test_a_changed_address_confirmed_again_still_invites_nobody_the_clinic_said_not_to(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'portal_invite' => 'no']);
        $this->emails->confirm($this->tokenSent());

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου',
            'email' => 'maria@work.example.com', 'portal_invite' => 'no']);
        $this->assertCount(2, $this->confirmations(), 'the new address is asked about');
        $this->emails->confirm($this->tokenSent());

        $this->assertSame('maria@work.example.com', $this->row($owner)['email_confirmed_as']);
        $this->assertSame([], $this->portalOffers());
        $this->assertCount(2, $this->sent(), 'the two confirmation links and nothing else');

        // Said «No» in the very save that changes the address.
        $other = $this->save(['name' => 'Γιώργος Δήμου', 'email' => 'giorgos@example.com']);
        $this->records->update('owners', $other, ['name' => 'Γιώργος Δήμου',
            'email' => 'giorgos@work.example.com', 'portal_invite' => 'no']);
        $this->emails->confirm($this->tokenSent());

        $this->assertSame([], $this->portalOffers());
        $this->assertCount(4, $this->sent(), 'two more confirmation links and still no invitation');
    }

    /**
     * An owner whose card says no to messages (owners.notify) is not asked to
     * confirm either: nothing on saving, nothing on changing the address, and
     * the button refused. Said «Yes» again, the next save sends the link.
     */
    public function test_an_owner_who_wants_no_messages_is_not_asked_to_confirm(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'notify' => 'no']);
        $this->assertSame([], $this->sent(), 'nothing on saving');

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου',
            'email' => 'maria@work.example.com', 'notify' => 'no']);
        $this->assertSame([], $this->sent(), 'nothing on changing the address');

        try {
            $this->emails->send($owner);
            $this->fail('a link was sent to an owner who wants no messages');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame(['This owner does not want emails, so no confirmation link is sent.'], $e->errors);
        }
        $this->assertSame([], $this->sent());
        $this->assertNull($this->row($owner)['email_token']);

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου',
            'email' => 'maria@work.example.com', 'notify' => 'yes']);
        $this->assertCount(1, $this->confirmations(), 'switched back, the link goes');
    }

    /** A confirmation that did not happen offers nothing. */
    public function test_an_address_changed_since_the_link_went_out_offers_nothing(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $token = $this->tokenSent();
        Tenant::table('owners')->where('owner_id', $owner)->update(['email' => 'maria@work.example.com']);

        try {
            $this->emails->confirm($token);
            $this->fail('an address that had changed was confirmed');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertSame([], $this->portalOffers());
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
        $this->assertCount(2, $this->confirmations());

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
        $this->assertCount(2, $this->confirmations());
    }

    /**
     * Coming back to the confirmed address sends no link — and so, but for the
     * save itself, no invitation: the portal is offered there (afterSave).
     */
    public function test_an_address_that_comes_back_confirmed_offers_the_portal(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $this->emails->confirm($this->tokenSent());
        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@work.example.com']);
        $offered = count($this->portalOffers());

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);

        $this->assertCount($offered + 1, $this->portalOffers());
    }

    /** «Invite to the owners' portal» back to «Yes» on a confirmed address sends the invitation then. */
    public function test_switching_the_invitation_on_for_a_confirmed_address_sends_it(): void
    {
        $owner = $this->save(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'portal_invite' => 'no']);
        $this->emails->confirm($this->tokenSent());
        $this->assertSame([], $this->portalOffers(), 'not invited while the card says no');

        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'portal_invite' => 'yes']);
        $this->assertCount(1, $this->portalOffers());

        // Saving it again, nothing changed, invites nobody a second time.
        $this->records->update('owners', $owner, ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'portal_invite' => 'yes']);
        $this->assertCount(1, $this->portalOffers());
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
