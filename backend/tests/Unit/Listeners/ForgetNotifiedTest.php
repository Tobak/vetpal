<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordSaved;
use App\Listeners\ForgetNotified;
use App\Repositories\NotifyRepository;
use App\Repositories\RecordRepository;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ForgetNotifiedTest extends TestCase
{
    /** @var MockInterface&NotifyRepository */
    private MockInterface $rows;

    /** @var MockInterface&RecordRepository */
    private MockInterface $records;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rows = Mockery::mock(NotifyRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
    }

    /** The saved appointment as it now stands, against which 'before' is compared. */
    private function saved(array $row): void
    {
        $this->records->shouldReceive('find')->with('appointments', 'A001')->andReturn($row);
    }

    private function handle(array $before, string $table = 'appointments'): void
    {
        (new ForgetNotified($this->rows, $this->records))->handle(new RecordSaved($table, 'A001', $before));
    }

    public function test_a_moved_appointment_is_no_longer_the_one_the_owner_was_told_about(): void
    {
        $this->saved(['start_time' => '2026-11-02 15:00:00', 'patient_id' => 'P001']);
        $this->rows->shouldReceive('forget')->once()->with('appointment', 'A001');

        $this->handle(['start_time' => '2026-11-02 10:00:00', 'patient_id' => 'P001']);
    }

    public function test_an_appointment_moved_to_another_pet_is_another_owner_who_has_heard_nothing(): void
    {
        $this->saved(['start_time' => '2026-11-02 10:00:00', 'patient_id' => 'P002']);
        $this->rows->shouldReceive('forget')->once()->with('appointment', 'A001');

        $this->handle(['start_time' => '2026-11-02 10:00:00', 'patient_id' => 'P001']);
    }

    /** Everything else about it can change: it is still the appointment they were told of. */
    public function test_the_stamps_stay_when_neither_the_time_nor_the_pet_changed(): void
    {
        $this->saved(['start_time' => '2026-11-02 10:00:00', 'patient_id' => 'P001', 'status' => 'cancelled']);
        $this->rows->shouldNotReceive('forget');

        $this->handle(['start_time' => '2026-11-02 10:00:00', 'patient_id' => 'P001', 'status' => 'scheduled']);
    }

    /**
     * A new record has no 'before' row and nothing was ever sent about it, and
     * a table the owner is never told about has no stamps to drop: neither is
     * even read back (the mocks would complain if it were).
     */
    public function test_nothing_is_read_for_a_new_record_or_a_table_nothing_is_sent_about(): void
    {
        $this->rows->shouldNotReceive('forget');

        $this->handle([]);
        $this->handle(['name' => 'Λούνα'], 'patients');
    }

    public function test_is_registered_for_the_event(): void
    {
        Event::fake();
        Event::assertListening(RecordSaved::class, ForgetNotified::class);
    }
}
