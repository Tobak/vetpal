<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Listeners\PushToOwner;
use App\Repositories\RecordRepository;
use App\Services\PortalPushService;
use App\Support\PortalNews;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Which saves are news and which are not, with no database behind them.
 *
 * Nearly every test here is about **not** sending: a clinic correcting a
 * reason, a reminder saved again, a completed appointment, a file of five
 * hundred rows imported at once. This listener runs inside every save the
 * clinic makes, and the cost of it being too eager is an owner's phone going
 * off about nothing.
 */
class PushToOwnerTest extends TestCase
{
    private MockInterface&PortalPushService $push;

    private MockInterface&RecordRepository $records;

    private PushToOwner $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = Mockery::mock(PortalPushService::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->listener = new PushToOwner($this->push, $this->records);
    }

    /* ------------------------------------------------------- appointments */

    public function test_a_new_appointment_is_news(): void
    {
        $this->theAppointment();
        $this->push->shouldReceive('aboutPet')->once()
            ->with('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->listener->handleSaved(new RecordSaved('appointments', 'A001', created: true));
    }

    public function test_an_appointment_moved_to_another_hour_is_news(): void
    {
        $this->theAppointment();
        $this->push->shouldReceive('aboutPet')->once()
            ->with('P001', PortalNews::MOVED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->listener->handleSaved(new RecordSaved('appointments', 'A001',
            ['start_time' => '2026-12-03 09:00:00', 'status' => 'scheduled']));
    }

    public function test_an_appointment_saved_without_moving_is_no_news(): void
    {
        $this->theAppointment();
        $this->push->shouldNotReceive('aboutPet');

        // The clinic correcting the reason, or writing the end time in.
        $this->listener->handleSaved(new RecordSaved('appointments', 'A001',
            ['start_time' => '2026-12-03 11:00:00', 'status' => 'scheduled']));
    }

    public function test_cancelling_one_tells_them_it_is_off(): void
    {
        $this->theAppointment(['status' => 'cancelled']);
        $this->push->shouldReceive('aboutPet')->once()
            ->with('P001', PortalNews::CALLED_OFF, '2026-12-03 11:00:00', 'appointments:A001');

        $this->listener->handleSaved(new RecordSaved('appointments', 'A001',
            ['start_time' => '2026-12-03 11:00:00', 'status' => 'scheduled']));
    }

    public function test_a_cancelled_one_saved_again_says_nothing_more(): void
    {
        $this->theAppointment(['status' => 'cancelled']);
        $this->push->shouldNotReceive('aboutPet');

        $this->listener->handleSaved(new RecordSaved('appointments', 'A001',
            ['start_time' => '2026-12-03 11:00:00', 'status' => 'cancelled']));
    }

    public function test_completed_and_no_show_are_the_clinics_own_record(): void
    {
        $this->push->shouldNotReceive('aboutPet');
        foreach (['completed', 'no_show'] as $status) {
            $this->records->shouldReceive('find')->with('appointments', 'A001')
                ->andReturn($this->appointment(['status' => $status]));
            $this->listener->handleSaved(new RecordSaved('appointments', 'A001',
                ['start_time' => '2026-12-03 09:00:00', 'status' => 'scheduled']));
        }
    }

    public function test_a_deleted_appointment_is_told_from_the_row_it_left(): void
    {
        $this->records->shouldNotReceive('find');
        $this->push->shouldReceive('aboutPet')->once()
            ->with('P001', PortalNews::CALLED_OFF, '2026-12-03 11:00:00', 'appointments:A001');

        // There is nothing left to read: RecordService hands the row over.
        $this->listener->handleDeleted(new RecordDeleted('appointments', 'A001', [], $this->appointment()));
    }

    public function test_a_delete_with_no_row_behind_it_says_nothing(): void
    {
        $this->push->shouldNotReceive('aboutPet');

        $this->listener->handleDeleted(new RecordDeleted('appointments', 'A001', []));
    }

    public function test_only_an_appointment_is_news_when_it_is_deleted(): void
    {
        $this->push->shouldNotReceive('aboutPet');

        // A deleted reminder or prescription is the clinic putting its own
        // records right, and «your prescription is gone» helps nobody.
        $this->listener->handleDeleted(new RecordDeleted('reminders', 'R001', [],
            ['reminder_id' => 'R001', 'patient_id' => 'P001', 'start_date' => '2026-12-03']));
        $this->listener->handleDeleted(new RecordDeleted('prescriptions', 'Q001', [],
            ['prescription_id' => 'Q001', 'patient_id' => 'P001']));
    }

    /* ----------------------------------------- reminders and prescriptions */

    public function test_a_reminder_is_news_the_once(): void
    {
        $this->records->shouldReceive('find')->with('reminders', 'R001')
            ->andReturn(['reminder_id' => 'R001', 'patient_id' => 'P001',
                'title' => 'Εμβόλιο λύσσας', 'start_date' => '2026-12-03']);
        $this->push->shouldReceive('aboutPet')->once()
            ->with('P001', PortalNews::REMINDER, '2026-12-03', 'reminders:R001');

        $this->listener->handleSaved(new RecordSaved('reminders', 'R001', created: true));
    }

    public function test_a_reminder_saved_again_is_not_six_new_reminders(): void
    {
        $this->push->shouldNotReceive('aboutPet');

        // Its occurrences are thrown away and remade on every save
        // (App\Services\NotificationService), so a corrected title would
        // otherwise send the owner all of them over again.
        $this->listener->handleSaved(new RecordSaved('reminders', 'R001'));
        $this->listener->handleSaved(new RecordSaved('reminders', 'R001', ['title' => 'Εμβόλιο']));
    }

    public function test_a_prescription_is_news_on_the_day_it_is_written(): void
    {
        $this->records->shouldReceive('find')->with('prescriptions', 'Q001')
            ->andReturn(['prescription_id' => 'Q001', 'patient_id' => 'P001', 'issued_on' => '2026-11-16']);
        // No date in it: it was written just now, and what is on it is not pushed.
        $this->push->shouldReceive('aboutPet')->once()
            ->with('P001', PortalNews::PRESCRIPTION, '', 'prescriptions:Q001');

        $this->listener->handleSaved(new RecordSaved('prescriptions', 'Q001', created: true));
    }

    public function test_a_prescription_corrected_is_no_news(): void
    {
        $this->push->shouldNotReceive('aboutPet');

        $this->listener->handleSaved(new RecordSaved('prescriptions', 'Q001'));
    }

    /* ----------------------------------------------------------- the rest */

    public function test_an_import_is_rows_and_not_news(): void
    {
        $this->push->shouldNotReceive('aboutPet');
        $this->records->shouldNotReceive('find');

        // Five hundred appointments in a file are not five hundred messages —
        // the same reason App\Listeners\SendEmailConfirmation stands back.
        $this->listener->handleSaved(new RecordSaved('appointments', 'A001', [], true, true));
        $this->listener->handleSaved(new RecordSaved('reminders', 'R001', [], true, true));
    }

    public function test_a_table_nobody_is_told_about_is_no_business_of_this(): void
    {
        $this->push->shouldNotReceive('aboutPet');
        $this->records->shouldNotReceive('find');

        $this->listener->handleSaved(new RecordSaved('owners', 'O001', created: true));
        $this->listener->handleSaved(new RecordSaved('visits', 'V001', created: true));
    }

    public function test_a_record_that_has_gone_between_the_save_and_this_says_nothing(): void
    {
        $this->records->shouldReceive('find')->with('appointments', 'A001')->andReturn(null);
        $this->push->shouldNotReceive('aboutPet');

        $this->listener->handleSaved(new RecordSaved('appointments', 'A001', created: true));
    }

    public function test_it_never_throws_whatever_happens(): void
    {
        $this->records->shouldReceive('find')->andThrow(new RuntimeException('the database is on fire'));
        $this->push->shouldNotReceive('aboutPet');

        // The record is saved by the time this runs, and an owner's phone is no
        // reason to tell a clinic its work failed. Returning at all is the
        // whole assertion; Mockery checks the rest when the test ends.
        $this->listener->handleSaved(new RecordSaved('appointments', 'A001', created: true));
        $this->addToAssertionCount(1);
    }

    /* ----------------------------------------------------------------- bits */

    private function appointment(array $overrides = []): array
    {
        return $overrides + ['appointment_id' => 'A001', 'patient_id' => 'P001',
            'start_time' => '2026-12-03 11:00:00', 'status' => 'scheduled'];
    }

    private function theAppointment(array $overrides = []): void
    {
        $this->records->shouldReceive('find')->with('appointments', 'A001')
            ->andReturn($this->appointment($overrides));
    }
}
