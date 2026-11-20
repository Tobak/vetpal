<?php

namespace Tests\Feature\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\VetInvitation;
use App\Services\VetInviteService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Sending an appointment to its vet against real rows: the invitation goes to
 * the address on the vet's card with the event attached, the appointment is
 * stamped, the act is logged — and another clinic's appointment is not there.
 */
class VetInviteServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private VetInviteService $service;

    private string $appointment;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app()->setLocale('en');
        config(['mail.locale' => null, 'mail.test_to.address' => null]);
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->seedClinic();
        $this->service = app(VetInviteService::class);
        $vet = $this->create('veterinarians', ['name' => 'Γιώργος Νικολάου', 'email' => 'giorgos@example.com', 'status' => 'active']);
        $this->appointment = $this->create('appointments', [
            'patient_id' => $this->makePatient()->patient_id, 'veterinarian_id' => $vet->veterinarian_id,
            'room_id' => $this->roomId(), 'start_time' => now()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i:s'),
            'status' => 'scheduled', 'reason' => 'Εμβόλιο',
        ])->appointment_id;
    }

    private function stamp(): ?string
    {
        return Tenant::table('appointments')->where('appointment_id', $this->appointment)->value('vet_invited_at');
    }

    public function test_the_vet_is_sent_the_appointment_as_an_invitation(): void
    {
        Event::fake([Acted::class]);
        $sent = $this->service->send($this->user, $this->appointment);

        $this->assertSame('giorgos@example.com', $sent['email']);
        $this->assertFalse($sent['cancel']);
        $this->assertNotNull($this->stamp());
        Mail::assertSent(VetInvitation::class, function (VetInvitation $mail) {
            $this->assertTrue($mail->hasTo('giorgos@example.com'));
            $this->assertFalse($mail->cancel);
            $this->assertStringContainsString('METHOD:REQUEST', $mail->ics);
            $this->assertStringContainsString('UID:appointment-'.$this->user->id.'-'.$this->appointment.'@', $mail->ics);
            $this->assertStringContainsString('Λούνα', $mail->ics);

            return true;
        });
        Event::assertDispatched(Acted::class, fn (Acted $a) => $a->action === 'vet_invited' && $a->id === $this->appointment);
    }

    /** Sent again: an update of the same event, and the event itself carries the appointment in full. */
    public function test_sending_again_is_an_update_of_the_same_event(): void
    {
        $this->service->send($this->user, $this->appointment);
        Mail::assertSent(VetInvitation::class, fn (VetInvitation $mail) => ! $mail->updated);

        $this->service->send($this->user, $this->appointment);

        $sent = [];
        Mail::assertSent(VetInvitation::class, function (VetInvitation $mail) use (&$sent) {
            $sent[] = $mail;

            return true;
        });
        $this->assertCount(2, $sent);
        $this->assertTrue($sent[1]->updated);
        $uid = fn (VetInvitation $mail) => preg_match('/^UID:(.+)$/m', $mail->ics, $m) ? trim($m[1]) : '';
        $this->assertSame($uid($sent[0]), $uid($sent[1]));
        $description = str_replace("\r\n ", '', $sent[1]->ics);
        $this->assertStringNotContainsString('Appointment: ', $description);
        $this->assertStringContainsString('Vet: Γιώργος Νικολάου', $description);
        $this->assertStringContainsString('Time: 11:00–11:30', $description);
    }

    public function test_the_card_reads_what_it_draws(): void
    {
        $this->assertSame(['vet' => 'Γιώργος Νικολάου', 'reach' => true, 'can' => true, 'cancel' => false, 'invited_at' => null, 'invited_vet' => null, 'same' => false, 'withdraw' => false],
            $this->service->state($this->appointment));
        $this->assertNull($this->service->state('A999'));
    }

    /** Cancelled after the vet had it: the same event, called off. */
    public function test_a_cancelled_appointment_the_vet_had_goes_as_a_cancellation(): void
    {
        $this->service->send($this->user, $this->appointment);
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->update(['status' => 'cancelled']);

        $sent = $this->service->send($this->user, $this->appointment);

        $this->assertTrue($sent['cancel']);
        Mail::assertSent(VetInvitation::class, fn (VetInvitation $mail) => $mail->cancel && str_contains($mail->ics, 'METHOD:CANCEL'));
    }

    /**
     * Given to another vet [421]: the cancellation goes to the one who has it,
     * by the address it was sent to, and the new vet's is a first invitation,
     * not an update.
     */
    public function test_a_change_of_vet_cancels_for_the_old_and_invites_the_new(): void
    {
        $this->service->send($this->user, $this->appointment);
        $new = $this->create('veterinarians', ['name' => 'Ελένη Παππά', 'email' => 'eleni@example.com', 'status' => 'active']);
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->update(['veterinarian_id' => $new->veterinarian_id]);

        $state = $this->service->state($this->appointment, $new->veterinarian_id);
        $this->assertSame('Γιώργος Νικολάου', $state['invited_vet']);
        $this->assertFalse($state['same']);
        $this->assertSame(['vet' => 'Ελένη Παππά', 'reach' => true], $state['other']);

        $withdrawn = $this->service->withdraw($this->user, $this->appointment);
        $this->assertSame('giorgos@example.com', $withdrawn['email']);
        $this->assertNull($this->stamp());

        $invited = $this->service->send($this->user, $this->appointment);
        $this->assertSame('eleni@example.com', $invited['email']);
        $this->assertSame('eleni@example.com', Tenant::table('appointments')->where('appointment_id', $this->appointment)->value('vet_invited_to'));

        $mails = [];
        Mail::assertSent(VetInvitation::class, function (VetInvitation $mail) use (&$mails) {
            $mails[] = $mail;

            return true;
        });
        $this->assertCount(3, $mails);
        $this->assertTrue($mails[1]->cancel);
        $this->assertTrue($mails[1]->hasTo('giorgos@example.com'));
        $this->assertTrue($mails[2]->hasTo('eleni@example.com'));
        $this->assertFalse($mails[2]->updated);
    }

    /**
     * Asked to renew [422]: the cancellation goes first and the updated
     * invitation after it, the invitation the newer of the two, and the vet
     * still has it afterwards.
     */
    public function test_renewing_sends_the_cancellation_and_then_the_update(): void
    {
        $this->service->send($this->user, $this->appointment);

        $sent = $this->service->send($this->user, $this->appointment, true);

        $this->assertTrue($sent['renewed']);
        $this->assertNotNull($this->stamp());
        $mails = [];
        Mail::assertSent(VetInvitation::class, function (VetInvitation $mail) use (&$mails) {
            $mails[] = $mail;

            return true;
        });
        $this->assertCount(3, $mails);
        [, $cancel, $update] = $mails;
        $this->assertTrue($cancel->cancel);
        $this->assertFalse($update->cancel);
        $this->assertTrue($update->updated);
        $sequence = fn (VetInvitation $mail) => preg_match('/^SEQUENCE:(\d+)/m', $mail->ics, $m) ? (int) $m[1] : 0;
        $this->assertGreaterThan($sequence($cancel), $sequence($update));
    }

    /** A vet who never had it has nothing to cancel first: it is a first invitation. */
    public function test_renewing_what_was_never_sent_is_a_plain_invitation(): void
    {
        $sent = $this->service->send($this->user, $this->appointment, true);

        $this->assertFalse($sent['renewed']);
        Mail::assertSent(VetInvitation::class, 1);
    }

    /**
     * While every email goes to the test address, the event names that
     * address [425]: a calendar applies a cancellation only to someone the
     * event invites, and the tester is who reads it.
     */
    public function test_while_mail_goes_to_the_test_address_the_event_invites_it(): void
    {
        config(['mail.test_to.address' => 'tester@example.com']);
        $this->service->send($this->user, $this->appointment);
        $this->service->withdraw($this->user, $this->appointment);

        Mail::assertSent(VetInvitation::class, function (VetInvitation $mail) {
            $ics = str_replace("\r\n ", '', $mail->ics);
            $this->assertStringContainsString(':mailto:tester@example.com', $ics);
            $this->assertStringNotContainsString('mailto:giorgos@example.com', $ics);

            return true;
        });
    }

    /** Sent for real, it invites the vet. */
    public function test_sent_for_real_the_event_invites_the_vet(): void
    {
        $this->service->send($this->user, $this->appointment);

        Mail::assertSent(VetInvitation::class, fn (VetInvitation $mail) => str_contains(str_replace("\r\n ", '', $mail->ics), ':mailto:giorgos@example.com'));
    }

    /** Nothing to take back from a vet who never had it. */
    public function test_withdrawing_what_was_never_sent_is_refused(): void
    {
        $this->expectException(RecordException::class);
        $this->service->withdraw($this->user, $this->appointment);
    }

    public function test_another_clinics_appointment_is_not_there(): void
    {
        $other = $this->otherClinic();

        $this->expectException(RecordException::class);
        Tenant::act($other->id, fn () => $this->service->send($other, $this->appointment));
    }
}
