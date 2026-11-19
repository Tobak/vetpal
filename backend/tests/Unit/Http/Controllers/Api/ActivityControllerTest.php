<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\ActivityController;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The activity log's controller [342], the service mocked: a day, a poll and
 * a seen mark, each the signed-in reader's and nothing the body says.
 */
class ActivityControllerTest extends TestCase
{
    /** @var MockInterface&ActivityService */
    private MockInterface $activity;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->activity = Mockery::mock(ActivityService::class);
        $this->user = new User;
        $this->user->id = 7;
    }

    private function by(array $query = [], array $body = []): Request
    {
        $request = Request::create('/api/activity', $body ? 'POST' : 'GET', $body);
        $request->query->replace($query);
        $request->setUserResolver(fn () => $this->user);

        return $request;
    }

    public function test_a_day_or_a_poll(): void
    {
        $this->activity->shouldReceive('day')->once()->with($this->user, '2026-11-18', null)->andReturn(['entries' => [], 'unseen' => 2]);
        $this->activity->shouldReceive('day')->once()->with($this->user, '2026-11-18', '90')->andReturn(['entries' => [], 'unseen' => 1]);
        $this->activity->shouldReceive('after')->once()->with($this->user, '41')->andReturn(['entries' => [], 'unseen' => 0]);

        $this->assertSame(2, (new ActivityController)->index($this->by(['day' => '2026-11-18']), $this->activity)->getData(true)['unseen']);
        // The next page of the day [344].
        $this->assertSame(1, (new ActivityController)->index($this->by(['day' => '2026-11-18', 'before' => '90']), $this->activity)->getData(true)['unseen']);
        $this->assertSame(0, (new ActivityController)->index($this->by(['after' => '41']), $this->activity)->getData(true)['unseen']);
    }

    /** The badge's own question [343]: the figure alone, null with nobody else in the practice. */
    public function test_the_live_figure(): void
    {
        $this->activity->shouldReceive('exists')->twice()->with($this->user)->andReturn(true, false);
        $this->activity->shouldReceive('unseen')->once()->with($this->user)->andReturn(3);

        $this->assertSame(['unseen' => 3], (new ActivityController)->unseen($this->by(), $this->activity)->getData(true));
        $this->assertSame(['unseen' => null], (new ActivityController)->unseen($this->by(), $this->activity)->getData(true));
    }

    public function test_seen_is_the_readers_own(): void
    {
        $this->activity->shouldReceive('seen')->once()->with($this->user, 41)->andReturn(0);

        $this->assertSame(['unseen' => 0], (new ActivityController)->seen($this->by([], ['id' => 41, 'person_id' => 1]), $this->activity)->getData(true));
    }
}
