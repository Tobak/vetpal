<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Repositories\ActivityRepository;
use App\Repositories\RecordRepository;
use App\Repositories\UserRepository;
use App\Services\ActivityService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The activity log's rules [342], with no database: who an act is signed by,
 * what is named and how, what a reader is handed, and who has a log at all.
 */
class ActivityServiceTest extends TestCase
{
    /** @var MockInterface&ActivityRepository */
    private MockInterface $log;

    /** @var MockInterface&RecordRepository */
    private MockInterface $records;

    /** @var MockInterface&UserRepository */
    private MockInterface $users;

    private ActivityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = Mockery::mock(ActivityRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->users = Mockery::mock(UserRepository::class);
        $this->service = new ActivityService($this->log, $this->records, $this->users);
    }

    private function person(int $id, string $name = 'Μαρία Παπαδοπούλου', ?int $clinic = null): User
    {
        $user = new User;
        $user->id = $id;
        $user->name = $name;
        $user->clinic_id = $clinic;

        return $user;
    }

    /** Signed by the person's own name, the record named from the record. */
    public function test_an_act_is_signed_and_named(): void
    {
        $this->records->shouldReceive('nameOf')->once()->with('appointments', 'A001')->andReturn('Λούνα · 2026-11-20 09:00');
        $this->log->shouldReceive('add')->once()->with(Mockery::on(fn (array $row) => $row['person_id'] === 7
            && $row['person_name'] === 'Μαρία Παπαδοπούλου' && $row['support'] === false && $row['action'] === 'created'
            && $row['subject_table'] === 'appointments' && $row['subject_id'] === 'A001'
            && $row['subject_name'] === 'Λούνα · 2026-11-20 09:00'))->andReturn(1);

        $this->service->record($this->person(7), false, 'created', 'appointments', 'A001');
        $this->addToAssertionCount(1);
    }

    /** Support is signed VetPal and is nobody's own act; a name given is not looked up. */
    public function test_support_is_signed_vetpal(): void
    {
        $this->records->shouldNotReceive('nameOf');
        $this->log->shouldReceive('add')->once()->with(Mockery::on(fn (array $row) => $row['person_id'] === null
            && $row['person_name'] === 'VetPal' && $row['support'] === true && $row['subject_name'] === 'Λούνα'))->andReturn(1);

        $this->service->record($this->person(7), true, 'deleted', 'patients', 'P001', 'Λούνα');
        $this->addToAssertionCount(1);
    }

    public function test_an_action_that_is_not_one_of_ours_writes_nothing(): void
    {
        $this->log->shouldNotReceive('add');

        $this->service->record($this->person(7), false, 'dropped_tables');
        $this->addToAssertionCount(1);
    }

    /** A practice of one has no log; a colleague always has one; an owner once they have people. */
    public function test_who_has_a_log(): void
    {
        $this->users->shouldReceive('peopleOf')->with(1)->andReturn([], [(object) ['id' => 2]]);

        $this->assertFalse($this->service->exists($this->person(1)));
        $this->assertTrue($this->service->exists($this->person(1)));
        $this->assertTrue($this->service->exists($this->person(2, 'Πέτρος', 1)));
    }

    /** With nobody else in the practice there is nothing unseen, and nothing is counted. */
    public function test_unseen_is_nothing_without_colleagues(): void
    {
        $this->users->shouldReceive('peopleOf')->andReturn([]);
        $this->log->shouldNotReceive('unseenFor');

        $this->assertSame(0, $this->service->unseen($this->person(1)));
    }

    /** A poll asked with something that is not an id answers nothing, and reads nothing. */
    public function test_a_poll_with_no_id_reads_nothing(): void
    {
        $this->log->shouldNotReceive('after');
        $this->log->shouldReceive('newestId')->andReturn(5);
        $this->users->shouldReceive('peopleOf')->andReturn([]);

        $this->assertSame([], $this->service->after($this->person(1), "5' OR 1=1")['entries']);
    }
}
