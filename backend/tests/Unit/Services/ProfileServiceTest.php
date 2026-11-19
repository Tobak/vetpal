<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BillingService;
use App\Services\ProfileService;
use App\Services\SmsService;
use App\Services\StorageService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The clinic's own settings, and in particular the two things a payment calls
 * here: the space it has bought and the plan it has moved to
 * (App\Services\OrderService::pay). The rows are mocked, so what is pinned is
 * exactly what is written and in which order.
 */
class ProfileServiceTest extends TestCase
{
    private const GB = 1024 ** 3;

    /** @var MockInterface&UserRepository */
    private MockInterface $users;

    /** @var MockInterface&AccountEventRepository */
    private MockInterface $events;

    /** @var MockInterface&StorageService */
    private MockInterface $storage;

    /** @var MockInterface&AuthService */
    private MockInterface $auth;

    private ProfileService $service;

    private User $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->users = Mockery::mock(UserRepository::class);
        $this->events = Mockery::mock(AccountEventRepository::class);
        $this->storage = Mockery::mock(StorageService::class);
        $this->auth = Mockery::mock(AuthService::class);
        $this->service = new ProfileService($this->users, $this->auth, $this->storage,
            $this->events, Mockery::mock(SmsService::class), Mockery::mock(BillingService::class));
        $this->clinic = new User;
        $this->clinic->id = 7;
        $this->clinic->plan = 'clinic';
        $this->clinic->paid_blocks = 0;
        $this->clinic->storage_limit = null;
        $this->storage->shouldReceive('settings')->andReturn(['blocks' => 0]);
    }

    /**
     * The name and what to call the reader go in one write, and an empty
     * second box is stored as **nothing** rather than as '': the dashboard's
     * greeting falls back to the name on null, and a blank string would greet
     * nobody by nothing (App\Services\AuthService::publicUser, [236]).
     */
    public function test_what_to_call_the_reader_is_written_beside_the_name_and_empty_is_nothing(): void
    {
        $user = new User;
        $this->auth->shouldReceive('publicUser')->with($user)->andReturn(['id' => 1]);
        $this->users->shouldReceive('update')->once()->with($user, ['name' => 'Lefkos Clinic', 'nickname' => 'Maria']);
        $this->assertSame(['id' => 1], $this->service->updateDetails($user, 'Lefkos Clinic', 'Maria'));

        $this->users->shouldReceive('update')->once()->with($user, ['name' => 'Lefkos Clinic', 'nickname' => null]);
        $this->service->updateDetails($user, 'Lefkos Clinic', '');

        // Nothing passed at all is the same thing: the caller says what is stored.
        $this->users->shouldReceive('update')->once()->with($user, ['name' => 'Lefkos Clinic', 'nickname' => null]);
        $this->service->updateDetails($user, 'Lefkos Clinic');
    }

    /**
     * The practice's own name and letterhead go in one write, on the clinic's
     * row — and an empty box is stored as **nothing** rather than as '', so a
     * line the practice does not have is left off the sheet instead of being
     * printed blank, and an empty name falls back to the account's
     * (App\Models\User::clinicName, [330]).
     */
    public function test_the_practices_name_and_letterhead_are_written_with_empties_as_nothing(): void
    {
        $this->auth->shouldReceive('publicUser')->with($this->clinic)->andReturn(['id' => 7]);
        $this->users->shouldReceive('update')->once()->with($this->clinic, ['clinic_name' => 'Κτηνιατρείο Λευκός',
            'address' => 'Λ. Αλεξάνδρας 12', 'town' => null]);

        $this->assertSame(['id' => 7], $this->service->updatePractice($this->clinic,
            ['clinic_name' => 'Κτηνιατρείο Λευκός', 'address' => 'Λ. Αλεξάνδρας 12', 'town' => '']));

        // The name taken back out again: null, and the account's name stands.
        $this->users->shouldReceive('update')->once()->with($this->clinic, ['clinic_name' => null]);
        $this->service->updatePractice($this->clinic, ['clinic_name' => '']);
    }

    public function test_moving_plan_writes_the_plan_and_the_room_it_leaves(): void
    {
        // Clinic to Pro with nothing bought or given: the allowance goes back to
        // null, which is what "whatever the plan comes with" is written as.
        $this->users->shouldReceive('setPlan')->once()->with($this->clinic, 'pro', null, 0);
        $this->events->shouldReceive('add')->once()
            ->with(7, $this->clinic, 'plan', 'clinic', 'pro', 49);

        $this->assertSame(['plan' => 'pro', 'storage' => ['blocks' => 0]],
            $this->service->changePlan($this->clinic, 'pro', 0));
    }

    public function test_the_room_an_administrator_gave_is_carried_over(): void
    {
        // 150 GB allowed on Clinic with nothing bought: 100 GB of it is a gift,
        // and moving to Basic leaves 5 + 100 — never Basic's 5 alone.
        $this->clinic->storage_limit = 150 * self::GB;
        $this->users->shouldReceive('setPlan')->once()->with($this->clinic, 'basic', (int) (105 * self::GB), 0);
        $this->events->shouldReceive('add')->once()->with(7, $this->clinic, 'plan', 'clinic', 'basic', 15);

        $this->service->changePlan($this->clinic, 'basic', 0);
    }

    /**
     * A move that takes space on writes two lines, and the SPACE one first.
     *
     * App\Services\BillingService::steps() reads the log newest first and
     * rewinds one field per line, so the plan has to be the newer of the two.
     * The other way round, the history it reconstructs pairs the new blocks
     * with the old plan and prices a period that never ran.
     */
    public function test_a_move_that_takes_space_on_writes_the_space_line_before_the_plan_line(): void
    {
        $this->users->shouldReceive('setPlan')->once()->with($this->clinic, 'basic', (int) (55 * self::GB), 1);
        // Both carry the rate the change left behind: Basic plus one block.
        $this->events->shouldReceive('add')->once()->with(7, $this->clinic, 'space', '0', '1', 19)->ordered();
        $this->events->shouldReceive('add')->once()->with(7, $this->clinic, 'plan', 'clinic', 'basic', 19)->ordered();

        $this->service->changePlan($this->clinic, 'basic', 1);
    }

    public function test_a_move_that_changes_no_space_writes_the_plan_line_alone(): void
    {
        // The blocks it already pays for are not a change, so there is nothing to
        // say about them: the log is a record of changes, not of state.
        $this->clinic->paid_blocks = 2;
        $this->clinic->storage_limit = 150 * self::GB;
        $this->users->shouldReceive('setPlan')->once()->with($this->clinic, 'pro', (int) (250 * self::GB), 2);
        $this->events->shouldReceive('add')->once()->with(7, $this->clinic, 'plan', 'clinic', 'pro', 57);

        $this->service->changePlan($this->clinic, 'pro', 2);
    }
}
