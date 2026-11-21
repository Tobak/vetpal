<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Mail\VetInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The vet's calendar invitation over the API: the card's state, the send —
 * with the message as it really leaves, the `.ics` attached as a calendar —
 * and the refusals.
 */
class VetInviteControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private string $appointment;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.locale' => null, 'mail.test_to.address' => null]);
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->seedClinic();
        $vet = $this->create('veterinarians', ['name' => 'Γιώργος Νικολάου', 'email' => 'giorgos@example.com', 'status' => 'active']);
        $this->appointment = $this->create('appointments', [
            'patient_id' => $this->makePatient()->patient_id, 'veterinarian_id' => $vet->veterinarian_id,
            'room_id' => $this->roomId(), 'start_time' => now()->addDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
            'status' => 'scheduled',
        ])->appointment_id;
    }

    public function test_the_card_reads_the_vet_and_whether_it_may_be_sent(): void
    {
        $this->api()->getJson("/api/appointments/{$this->appointment}/vet-invite")
            ->assertOk()->assertJsonPath('data.vet', 'Γιώργος Νικολάου')->assertJsonPath('data.can', true)
            ->assertJsonPath('data.invited_at', null);
        $this->api()->getJson('/api/appointments/A999/vet-invite')->assertOk()->assertJsonPath('data', null);
    }

    public function test_sending_mails_the_vet_an_ics_and_the_calendar_shows_it(): void
    {
        $sent = $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite");

        $sent->assertOk()->assertJsonPath('email', 'giorgos@example.com');
        $this->assertSame('The invitation was sent to giorgos@example.com.', $sent->json('message'));

        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $message = $transport->messages()->last()?->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $raw = $message->toString();
        $this->assertStringContainsString('Content-Type: text/calendar; method=REQUEST; charset=UTF-8', $raw);
        $this->assertStringContainsString('invite.ics', $raw);

        // The week carries the stamp, so the calendar's button is lit.
        $week = $this->api()->getJson('/api/calendar?week='.now()->addDay()->format('Y-m-d'))->assertOk();
        $row = collect($week->json('appointments'))->firstWhere('id', $this->appointment);
        $this->assertTrue($row['invite_reach']);
        $this->assertNotNull($row['vet_invited_at']);
    }

    public function test_a_vet_without_an_email_is_refused(): void
    {
        $vet = $this->create('veterinarians', ['name' => 'Χωρίς Email', 'status' => 'active']);
        $id = $this->create('appointments', [
            'patient_id' => $this->makePatient()->patient_id, 'veterinarian_id' => $vet->veterinarian_id,
            'room_id' => $this->roomId(), 'start_time' => now()->addDay()->setTime(12, 0)->format('Y-m-d H:i:s'), 'status' => 'scheduled',
        ])->appointment_id;

        $this->api()->postJson("/api/appointments/$id/vet-invite")->assertStatus(422);
    }

    /** Deleted with the vet's box ticked [421]: the cancellation goes once the appointment is gone. */
    public function test_deleting_with_the_vet_ticked_sends_the_cancellation(): void
    {
        Mail::fake();
        $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite")->assertOk();

        $deleted = $this->api()->deleteJson("/api/records/appointments/{$this->appointment}?vet=1")->assertOk();

        $this->assertStringContainsString('giorgos@example.com', $deleted->json('message'));
        Mail::assertSent(VetInvitation::class, fn (VetInvitation $mail) => $mail->cancel && str_contains($mail->ics, 'METHOD:CANCEL'));
    }

    /** Without it, nothing is sent: the box is the clinic's to untick. */
    public function test_deleting_without_the_vet_ticked_sends_nothing(): void
    {
        Mail::fake();
        $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite")->assertOk();

        $this->api()->deleteJson("/api/records/appointments/{$this->appointment}")->assertOk();

        Mail::assertSent(VetInvitation::class, 1);
    }

    public function test_withdraw_sends_the_cancellation_and_clears_the_stamp(): void
    {
        Mail::fake();
        $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite")->assertOk();

        $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite/withdraw")
            ->assertOk()->assertJsonPath('cancel', true)->assertJsonPath('invited_at', null);
        $this->api()->getJson("/api/appointments/{$this->appointment}/vet-invite")->assertJsonPath('data.invited_at', null);
    }

    public function test_renew_says_both_went(): void
    {
        Mail::fake();
        $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite")->assertOk();

        $this->api()->postJson("/api/appointments/{$this->appointment}/vet-invite", ['renew' => true])
            ->assertOk()->assertJsonPath('renewed', true)
            ->assertJsonPath('message', 'The updated invitation was sent to giorgos@example.com.');
    }

    public function test_it_needs_a_login(): void
    {
        $this->postJson("/api/appointments/{$this->appointment}/vet-invite")->assertUnauthorized();
    }
}
