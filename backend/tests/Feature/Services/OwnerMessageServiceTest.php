<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Mail\OwnerMessage;
use App\Services\OwnerMessageService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Writing to an owner against real rows: a confirmed address is written to,
 * an unconfirmed one is not, and one clinic can't write to another's owners.
 */
class OwnerMessageServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private OwnerMessageService $service;

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app()->setLocale('en');
        config(['mail.locale' => null, 'mail.test_to.address' => null]);
        $this->seedClinic();
        $this->service = app(OwnerMessageService::class);
        $this->owner = $this->confirmed('maria@example.com')->owner_id;
    }

    /** An owner whose address they have confirmed — the only kind written to. */
    private function confirmed(string $email, string $name = 'Μαρία Παπαδοπούλου'): object
    {
        $owner = $this->create('owners', ['name' => $name, 'email' => $email]);
        Tenant::table('owners')->where('owner_id', $owner->owner_id)
            ->update(['email_confirmed_as' => $email, 'email_confirmed_at' => now()->format('Y-m-d H:i:s')]);

        return $owner;
    }

    public function test_it_writes_to_an_owner_whose_address_is_confirmed(): void
    {
        $sent = $this->service->send($this->owner, 'Κλειστά τη Δευτέρα', "Αγαπητή Μαρία,\nκλειστά τη Δευτέρα.");

        $this->assertSame('maria@example.com', $sent['email']);
        $this->assertSame('Μαρία Παπαδοπούλου', $sent['owner']);
        Mail::assertSent(OwnerMessage::class, function (OwnerMessage $mail) {
            $this->assertSame($this->user->name, $mail->clinic);
            $this->assertSame("Αγαπητή Μαρία,\nκλειστά τη Δευτέρα.", $mail->body);

            return true;
        });
    }

    /** The address the clinic typed is not the address the owner confirmed. */
    public function test_an_address_changed_since_it_was_confirmed_is_not_written_to(): void
    {
        Tenant::table('owners')->where('owner_id', $this->owner)->update(['email' => 'maria@work.example.com']);

        $this->expectException(RecordException::class);
        try {
            $this->service->send($this->owner, 'Θέμα', 'Κείμενο');
        } finally {
            Mail::assertNothingSent();
        }
    }

    public function test_an_owner_who_never_confirmed_is_not_written_to(): void
    {
        $waiting = $this->create('owners', ['name' => 'Νίκος Γεωργίου', 'email' => 'nikos@example.com'])->owner_id;

        $this->expectExceptionMessage('This owner has not confirmed their email address yet, so nothing can be sent to it.');
        try {
            $this->service->send($waiting, 'Θέμα', 'Κείμενο');
        } finally {
            Mail::assertNothingSent();
        }
    }

    /** Another clinic's owner is not this clinic's to write to, code and all. */
    public function test_another_clinic_s_owner_is_not_found(): void
    {
        $other = $this->otherClinic();
        // Two of theirs, so the second carries a code this clinic hasn't got: codes
        // start again per clinic, and O001 is every clinic's first owner — including
        // this one's, which would make the lookup find our own and send after all.
        $theirs = Tenant::act($other->id, function () {
            $this->confirmed('first@example.com', 'Πρώτος');

            return $this->confirmed('other@example.com', 'Άλλος')->owner_id;
        });
        $this->assertNotSame($this->owner, $theirs);

        try {
            $this->service->send($theirs, 'Θέμα', 'Κείμενο');
            $this->fail('wrote to another clinic s owner');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        Mail::assertNothingSent();
    }

    /**
     * Nothing about it is remembered on the owner's row: there is no record
     * this was about, so there is nothing to tick and nothing a second
     * message would be a resend of. The confirmation the row does keep is
     * left exactly as it was.
     */
    public function test_it_leaves_the_owner_s_row_alone(): void
    {
        $before = (array) Tenant::table('owners')->where('owner_id', $this->owner)->first();

        $this->service->send($this->owner, 'Θέμα', 'Κείμενο');

        $this->assertSame($before, (array) Tenant::table('owners')->where('owner_id', $this->owner)->first());
    }
}
