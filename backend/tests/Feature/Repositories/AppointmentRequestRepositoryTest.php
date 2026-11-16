<?php

namespace Tests\Feature\Repositories;

use App\Repositories\AppointmentRequestRepository;
use App\Repositories\RecordRepository;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The same queries against a real database, where what the shapes in the
 * unit test *mean* can be proved: that an owner at two practices reads both
 * and nothing else, that codes repeating between clinics never cross, and
 * that the two conditional writes each change a row exactly once.
 */
class AppointmentRequestRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private AppointmentRequestRepository $requests;

    /** Clinic A's owner and pet (the test's own clinic). */
    private object $owner;

    private object $pet;

    /** Clinic B: the same address, its own codes. */
    private int $otherId;

    private object $otherOwner;

    private object $otherPet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->requests = app(AppointmentRequestRepository::class);
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->pet = $this->create('patients', ['owner_id' => $this->owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog')]);

        $other = $this->otherClinic();
        $this->otherId = $other->id;
        [$this->otherOwner, $this->otherPet] = Tenant::act($other->id, fn () => [
            $o = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]),
            $this->create('patients', ['owner_id' => $o->owner_id, 'name' => 'Νίκη',
                'species_id' => $this->speciesId('Cat')]),
        ]);
    }

    /** A client of both practices. */
    private function who(): PortalOwner
    {
        return PortalOwner::of(self::EMAIL, [
            (object) ['user_id' => $this->user->id, 'owner_id' => $this->owner->owner_id,
                'clinic' => 'A', 'clinic_email' => 'a@example.com'],
            (object) ['user_id' => $this->otherId, 'owner_id' => $this->otherOwner->owner_id,
                'clinic' => 'B', 'clinic_email' => 'b@example.com'],
        ]);
    }

    private function ask(int $clinicId, string $patientId, string $day, string $status = 'pending'): string
    {
        return Tenant::act($clinicId, fn () => app(RecordRepository::class)
            ->insertWithNewId('appointment_requests', ['patient_id' => $patientId, 'preferred_date' => $day,
                'part_of_day' => 'morning', 'urgency' => 'asap', 'status' => $status,
                'requested_at' => now()->format('Y-m-d H:i:s')]));
    }

    public function test_an_owner_at_two_practices_reads_both_and_nothing_else(): void
    {
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');
        $this->ask($this->otherId, $this->otherPet->patient_id, '2026-12-02');
        // Another client of clinic A, whose ask is none of theirs.
        $stranger = $this->create('owners', ['name' => 'Κώστας', 'email' => 'kostas@example.com']);
        $theirPet = $this->create('patients', ['owner_id' => $stranger->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);
        $this->ask($this->user->id, $theirPet->patient_id, '2026-12-03');

        $read = $this->requests->forOwner($this->who(), null, 50);

        $this->assertCount(2, $read);
        $this->assertEqualsCanonicalizing(['Λούνα', 'Νίκη'], array_column($read, 'patient'));
    }

    /** Codes repeat between practices, so the pair is what means one pet. */
    public function test_the_same_pet_code_at_two_practices_never_crosses(): void
    {
        $this->assertSame($this->pet->patient_id, $this->otherPet->patient_id, 'both are P001');
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');
        $this->ask($this->otherId, $this->otherPet->patient_id, '2026-12-02');

        // One clinic's pair alone, asked about that code: only that clinic's row.
        $read = $this->requests->forOwner($this->who()->at($this->otherId), $this->otherPet->patient_id, 50);

        $this->assertCount(1, $read);
        $this->assertSame('Νίκη', $read[0]->patient);
        $this->assertSame($this->otherId, (int) $read[0]->user_id);
    }

    public function test_an_owner_nobody_lists_reads_nothing(): void
    {
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');

        $this->assertSame([], $this->requests->forOwner(PortalOwner::of('nobody@example.com', []), null, 50));
        $this->assertSame(0, $this->requests->countPending(PortalOwner::of('nobody@example.com', [])));
    }

    public function test_the_pending_count_is_per_practice(): void
    {
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-05');
        $this->ask($this->otherId, $this->otherPet->patient_id, '2026-12-02');
        // Answered ones are not waiting.
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-09', 'declined');

        $this->assertSame(2, $this->requests->countPending($this->who()->at($this->user->id)));
        $this->assertSame(1, $this->requests->countPending($this->who()->at($this->otherId)));
    }

    public function test_withdrawing_changes_the_row_once(): void
    {
        $id = $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');

        $this->assertTrue($this->requests->withdraw($this->user->id, $id, '2026-11-16 09:00:00'));
        $this->assertFalse($this->requests->withdraw($this->user->id, $id, '2026-11-16 09:05:00'));

        $row = Tenant::act($this->user->id, fn () => $this->requests->find($id));
        $this->assertSame('withdrawn', $row->status);
        $this->assertSame('2026-11-16 09:00:00', $row->answered_at);
    }

    /** Another clinic's id cannot withdraw this clinic's row. */
    public function test_withdrawing_names_the_clinic_the_row_belongs_to(): void
    {
        $id = $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');

        $this->assertFalse($this->requests->withdraw($this->otherId, $id, '2026-11-16 09:00:00'));
        $this->assertSame('pending', Tenant::act($this->user->id, fn () => $this->requests->find($id))->status);
    }

    public function test_the_queue_is_soonest_first_and_one_practices_own(): void
    {
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-05');
        $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');
        $this->ask($this->otherId, $this->otherPet->patient_id, '2026-11-20');

        $queue = Tenant::act($this->user->id, fn () => $this->requests->pending(10));

        $this->assertSame(['2026-12-01', '2026-12-05'], array_column($queue, 'preferred_date'));
        $this->assertSame('Μαρία Παπαδοπούλου', $queue[0]->owner);
        $this->assertSame(2, Tenant::act($this->user->id, fn () => $this->requests->pendingCount()));
    }

    public function test_answering_writes_the_link_and_only_once(): void
    {
        $id = $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');
        $appointment = $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => '2026-12-01 10:00:00', 'status' => 'scheduled']);

        Tenant::act($this->user->id, function () use ($id, $appointment) {
            $this->assertTrue($this->requests->answer($id, 'booked', $appointment->appointment_id, '2026-11-16 09:00:00'));
            $this->assertFalse($this->requests->answer($id, 'declined', null, '2026-11-16 09:05:00'));

            $row = $this->requests->find($id);
            $this->assertSame('booked', $row->status);
            $this->assertSame($appointment->appointment_id, $row->appointment_id);
        });
    }

    /**
     * Deleting the appointment only clears the link (the database does it, by
     * the user copy the write put there): the request goes on saying it was
     * booked, and no longer says what as.
     */
    public function test_deleting_the_appointment_only_clears_the_link(): void
    {
        $id = $this->ask($this->user->id, $this->pet->patient_id, '2026-12-01');
        $appointment = $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => '2026-12-01 10:00:00', 'status' => 'scheduled']);

        Tenant::act($this->user->id, function () use ($id, $appointment) {
            $this->requests->answer($id, 'booked', $appointment->appointment_id, '2026-11-16 09:00:00');
            Tenant::table('appointments')->where('appointment_id', $appointment->appointment_id)->delete();

            $row = $this->requests->find($id);
            $this->assertSame('booked', $row->status);
            $this->assertNull($row->appointment_id);
        });
    }
}
