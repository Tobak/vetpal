<?php

namespace Tests\Unit\Services;

use App\Models\Appointment;
use App\Models\Patient;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Services\AppointmentService;
use Illuminate\Support\Collection;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** What is said about a saved appointment, with a mocked repository: no database. */
class AppointmentServiceTest extends TestCase
{
    private MockInterface&AppointmentRepository $appointments;

    private MockInterface&RecordRepository $records;

    private AppointmentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->appointments = Mockery::mock(AppointmentRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->records->shouldReceive('value')->with('rooms', 'W001', 'name')->andReturn('Αίθουσα 1')->byDefault();
        $this->service = new AppointmentService($this->appointments, $this->records);
    }

    /** An appointment of this room at this hour, for the repository to answer with. */
    private function clash(string $id, string $start, ?string $end, ?string $patient = 'Λούνα', ?string $kept = null): Appointment
    {
        $a = new Appointment(['appointment_id' => $id, 'start_time' => $start, 'end_time' => $end, 'status' => 'scheduled',
            'patient_name' => $kept]);
        $a->setRelation('patient', $patient === null ? null : new Patient(['name' => $patient]));

        return $a;
    }

    private function row(array $over = []): array
    {
        return $over + ['appointment_id' => 'A001', 'room_id' => 'W001', 'status' => 'scheduled',
            'start_time' => '2026-11-02 10:00:00', 'end_time' => '2026-11-02 10:30:00'];
    }

    public function test_names_the_room_the_hours_and_the_pet_of_every_clash(): void
    {
        $this->appointments->shouldReceive('clashesIn')->once()
            ->with('W001', '2026-11-02 10:00:00', '2026-11-02 10:30:00', 'A001', 30)
            ->andReturn(new Collection([
                $this->clash('A002', '2026-11-02 10:15:00', '2026-11-02 10:45:00'),
                $this->clash('A003', '2026-11-02 09:50:00', null, 'Μίλο'),
            ]));

        $this->assertSame([
            'Room «Αίθουσα 1» is taken 10:15–10:45 (Λούνα).',
            // No end of its own: it holds the room for the assumed half-hour.
            'Room «Αίθουσα 1» is taken 09:50–10:20 (Μίλο).',
        ], $this->service->rowWarnings($this->row()));
    }

    /** Nothing in the way: nothing said. */
    public function test_an_empty_room_is_worth_no_word(): void
    {
        $this->appointments->shouldReceive('clashesIn')->once()->andReturn(new Collection);

        $this->assertSame([], $this->service->rowWarnings($this->row()));
    }

    /** A booking with no end of its own is read as holding the room for half an hour. */
    public function test_a_booking_without_an_end_asks_about_the_assumed_half_hour(): void
    {
        $this->appointments->shouldReceive('clashesIn')->once()
            ->with('W001', '2026-11-02 10:00:00', '2026-11-02 10:30:00', 'A001', 30)
            ->andReturn(new Collection);

        $this->service->rowWarnings($this->row(['end_time' => null]));
    }

    /**
     * Only a booking that holds the room: a cancelled, completed or no-show
     * appointment takes nothing, and one whose room was deleted is in no room
     * to clash in. None of them asks the database anything.
     */
    public function test_nothing_is_asked_about_a_row_that_holds_no_room(): void
    {
        $this->appointments->shouldNotReceive('clashesIn');

        foreach (['cancelled', 'completed', 'no_show'] as $status) {
            $this->assertSame([], $this->service->rowWarnings($this->row(['status' => $status])), $status);
        }
        $this->assertSame([], $this->service->rowWarnings($this->row(['room_id' => null])));
    }

    /**
     * A clash whose pet has been deleted is named by the name the appointment
     * **kept** of it (the Registry's 'keeps_name') — and, with not even that, by
     * the room and the hour alone. Never by the appointment's code: a clinic has
     * never been shown one and would not know what to do with it.
     */
    public function test_a_clash_without_a_patient_is_named_by_the_name_it_kept(): void
    {
        $this->appointments->shouldReceive('clashesIn')->once()
            ->andReturn(new Collection([$this->clash('A009', '2026-11-02 10:00:00', '2026-11-02 10:30:00', null, 'Λούνα — Μαρία')]));
        $this->assertSame(['Room «Αίθουσα 1» is taken 10:00–10:30 (Λούνα — Μαρία).'], $this->service->rowWarnings($this->row()));

        $this->appointments->shouldReceive('clashesIn')->once()
            ->andReturn(new Collection([$this->clash('A009', '2026-11-02 10:00:00', '2026-11-02 10:30:00', null)]));
        $this->assertSame(['Room «Αίθουσα 1» is taken 10:00–10:30.'], $this->service->rowWarnings($this->row()));
    }

    /** A room deleted between the save and the word is named by its code, not by nothing. */
    public function test_a_room_without_a_name_is_named_by_its_code(): void
    {
        $this->records->shouldReceive('value')->with('rooms', 'W007', 'name')->andReturn(null);
        $this->appointments->shouldReceive('clashesIn')->once()
            ->andReturn(new Collection([$this->clash('A002', '2026-11-02 10:00:00', '2026-11-02 10:30:00')]));

        $this->assertSame(['Room «W007» is taken 10:00–10:30 (Λούνα).'],
            $this->service->rowWarnings($this->row(['room_id' => 'W007'])));
    }

    public function test_the_word_is_the_clinics_own_language(): void
    {
        app()->setLocale('el');
        $this->appointments->shouldReceive('clashesIn')->once()
            ->andReturn(new Collection([$this->clash('A002', '2026-11-02 10:15:00', '2026-11-02 10:45:00')]));

        $this->assertSame(['Η αίθουσα «Αίθουσα 1» είναι κατειλημμένη 10:15–10:45 (Λούνα).'],
            $this->service->rowWarnings($this->row()));
    }
}
