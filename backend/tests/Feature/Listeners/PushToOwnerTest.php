<?php

namespace Tests\Feature\Listeners;

use App\Models\PortalUser;
use App\Support\PortalNews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/**
 * The whole way through: the clinic works in its own app, and the animal's
 * owner is told on their phone.
 *
 * Every case here goes through the **real API**, because that is the only
 * way to know the listener is wired up at all — Laravel discovers it, and a
 * listener nobody registers passes every unit test it has.
 */
class PushToOwnerTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    private object $pet;

    private PortalUser $reader;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Mail::fake();
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->seedClinic();
        $this->pushIsOn();
        $this->pet = $this->makePatient();
        // makePatient's owner is maria@example.com, which is the account's address:
        // that is the whole of the link between a clinic's records and a reader.
        $this->reader = $this->portalUser('maria@example.com');
        $this->aDevice((int) $this->reader->id);
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    public function test_booking_an_appointment_tells_the_owner(): void
    {
        $this->api()->postJson('/api/records/appointments', $this->appointmentData())->assertCreated();

        $this->assertSame(PortalNews::BOOKED, $this->pushedPayloads()[0]['kind']);
        $this->assertStringContainsString('Λούνα', $this->pushedPayloads()[0]['body']);
    }

    public function test_moving_it_tells_them_the_new_hour(): void
    {
        $id = $this->api()->postJson('/api/records/appointments', $this->appointmentData())->json('data.appointment_id');
        $this->pushes->sent = [];

        $this->api()->putJson("/api/records/appointments/$id",
            $this->appointmentData(['start_time' => now()->addDays(8)->format('Y-m-d 15:00:00')]))->assertOk();

        $this->assertCount(1, $this->pushed());
        $this->assertSame(PortalNews::MOVED, $this->pushedPayloads()[0]['kind']);
        $this->assertStringContainsString('15:00', $this->pushedPayloads()[0]['body']);
    }

    public function test_saving_it_without_moving_it_tells_them_nothing(): void
    {
        $id = $this->api()->postJson('/api/records/appointments', $this->appointmentData())->json('data.appointment_id');
        $this->pushes->sent = [];

        $this->api()->putJson("/api/records/appointments/$id",
            $this->appointmentData(['reason' => 'Εμβόλιο λύσσας']))->assertOk();

        $this->assertSame([], $this->pushed());
    }

    public function test_cancelling_it_tells_them_it_is_off(): void
    {
        $id = $this->api()->postJson('/api/records/appointments', $this->appointmentData())->json('data.appointment_id');
        $this->pushes->sent = [];

        $this->api()->putJson("/api/records/appointments/$id",
            $this->appointmentData(['status' => 'cancelled']))->assertOk();

        $this->assertSame(PortalNews::CALLED_OFF, $this->pushedPayloads()[0]['kind']);
    }

    /**
     * The one the portal's own polling could never manage: a row that has
     * gone is no proof of a cancellation (portal-watch.ts says why), so this
     * is the only thing that can say it.
     */
    public function test_deleting_it_tells_them_it_is_off(): void
    {
        $id = $this->api()->postJson('/api/records/appointments', $this->appointmentData())->json('data.appointment_id');
        $this->pushes->sent = [];

        $this->api()->deleteJson("/api/records/appointments/$id")->assertOk();

        $this->assertCount(1, $this->pushed());
        $this->assertSame(PortalNews::CALLED_OFF, $this->pushedPayloads()[0]['kind']);
    }

    public function test_setting_a_reminder_tells_them_the_day_and_not_what_it_is_for(): void
    {
        $this->api()->postJson('/api/records/reminders', [
            'patient_id' => $this->pet->patient_id,
            'title' => 'Εμβόλιο λύσσας',
            'start_date' => now()->addDays(20)->format('Y-m-d'),
        ])->assertCreated();

        $body = $this->pushedPayloads()[0]['body'];
        $this->assertSame(PortalNews::REMINDER, $this->pushedPayloads()[0]['kind']);
        $this->assertStringContainsString('Λούνα', $body);
        // The one medical word in the whole feature, and it stays out of it.
        $this->assertStringNotContainsString('Εμβόλιο', $body);
    }

    public function test_sharing_a_document_tells_them_once_and_names_nothing(): void
    {
        $id = $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments", [
            'file' => $this->pdf(), 'kind' => 'lab', 'title' => 'Αιματολογικές',
        ])->assertCreated()->json('data.id');
        $this->pushes->sent = [];

        $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments/share",
            ['ids' => [$id], 'shared' => true])->assertOk();

        $this->assertCount(1, $this->pushed());
        $this->assertSame(PortalNews::FILE, $this->pushedPayloads()[0]['kind']);
        $this->assertStringNotContainsString('Αιματολογικές', $this->pushedPayloads()[0]['body']);
    }

    public function test_taking_a_document_back_says_nothing(): void
    {
        $id = $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments", [
            'file' => $this->pdf(), 'kind' => 'lab', 'title' => 'Αιματολογικές',
        ])->assertCreated()->json('data.id');
        $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments/share",
            ['ids' => [$id], 'shared' => true])->assertOk();
        $this->pushes->sent = [];

        $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments/share",
            ['ids' => [$id], 'shared' => false])->assertOk();

        $this->assertSame([], $this->pushed());
    }

    public function test_declining_a_request_tells_them_and_booking_one_does_not_say_it_twice(): void
    {
        $declined = $this->aRequest();
        $this->api()->postJson("/api/appointment-requests/{$declined->request_id}/declined")->assertOk();

        $this->assertCount(1, $this->pushed());
        $this->assertSame(PortalNews::DECLINED, $this->pushedPayloads()[0]['kind']);

        // Booked: the clinic makes the appointment (one push, with the hour in
        // it) and then answers the request, which adds nothing of its own.
        $this->pushes->sent = [];
        $booked = $this->aRequest();
        $id = $this->api()->postJson('/api/records/appointments', $this->appointmentData())->json('data.appointment_id');
        $this->api()->postJson("/api/appointment-requests/{$booked->request_id}/booked",
            ['appointment_id' => $id])->assertOk();

        $this->assertCount(1, $this->pushed());
        $this->assertSame(PortalNews::BOOKED, $this->pushedPayloads()[0]['kind']);
    }

    public function test_an_owner_without_a_portal_account_is_simply_not_told(): void
    {
        $other = $this->create('owners', ['name' => 'Κώστας', 'email' => 'kostas@example.com']);
        $theirPet = $this->create('patients', ['owner_id' => $other->owner_id,
            'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);

        $this->api()->postJson('/api/records/appointments',
            $this->appointmentData(['patient_id' => $theirPet->patient_id]))->assertCreated();

        $this->assertSame([], $this->pushed());
    }

    public function test_with_push_off_a_clinics_work_goes_on_exactly_as_before(): void
    {
        config(['webpush.public_key' => '', 'webpush.private_key' => '']);

        $this->api()->postJson('/api/records/appointments', $this->appointmentData())->assertCreated();

        $this->assertSame([], $this->pushed());
    }

    /* ----------------------------------------------------------------- bits */

    private function appointmentData(array $overrides = []): array
    {
        return $overrides + [
            'patient_id' => $this->pet->patient_id,
            'room_id' => $this->roomId(),
            'start_time' => now()->addDays(8)->format('Y-m-d 10:00:00'),
            'status' => 'scheduled',
        ];
    }

    private function aRequest(): object
    {
        return $this->create('appointment_requests', [
            'patient_id' => $this->pet->patient_id,
            'preferred_date' => now()->addDays(8)->format('Y-m-d'),
            'part_of_day' => 'morning', 'urgency' => 'asap',
            'status' => 'pending', 'requested_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
