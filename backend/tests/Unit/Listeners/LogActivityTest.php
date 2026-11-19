<?php

namespace Tests\Unit\Listeners;

use App\Events\Acted;
use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Listeners\LogActivity;
use App\Models\User;
use App\Services\ActivityService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * What the activity log is told [342], and what it is not: only a person's
 * acts, in a clinic, and only the ones somebody would want to read.
 */
class LogActivityTest extends TestCase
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
        $this->user->is_admin = false;
        Tenant::set(7);
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    /** The current request, signed in as `$user` (or nobody), with a session that may say who is really there. */
    private function signedIn(?User $user, array $session = []): void
    {
        $request = Request::create('/api/records/rooms', 'POST');
        $store = new Store('test', new ArraySessionHandler(10));
        $store->put($session);
        $request->setLaravelSession($store);
        // Bound first: rebinding the request makes the auth provider put its own
        // user resolver back on it, which would sign the request out again.
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => $user);
    }

    private function listener(): LogActivity
    {
        return new LogActivity($this->activity);
    }

    public function test_a_save_a_change_and_a_deletion_are_written(): void
    {
        $this->signedIn($this->user);
        $this->activity->shouldReceive('record')->once()->with($this->user, false, 'created', 'rooms', 'W002', null, null);
        $this->activity->shouldReceive('record')->once()->with($this->user, false, 'updated', 'rooms', 'W002', null, null);
        $this->activity->shouldReceive('record')->once()->with($this->user, false, 'deleted', 'rooms', 'W002', 'Αίθουσα 2', null);

        $this->listener()->handleSaved(new RecordSaved('rooms', 'W002', created: true));
        $this->listener()->handleSaved(new RecordSaved('rooms', 'W002'));
        $this->listener()->handleDeleted(new RecordDeleted('rooms', 'W002', name: 'Αίθουσα 2'));
        $this->addToAssertionCount(1);
    }

    /** An unchanged save, an import's rows and a record's parts are not acts. */
    public function test_what_is_not_an_act(): void
    {
        $this->signedIn($this->user);
        $this->activity->shouldNotReceive('record');

        $this->listener()->handleSaved(new RecordSaved('rooms', 'W002', changed: false));
        $this->listener()->handleSaved(new RecordSaved('owners', 'O001', bulk: true, created: true));
        $this->listener()->handleSaved(new RecordSaved('stock_usage', 'U001', created: true));
        $this->listener()->handleDeleted(new RecordDeleted('prescription_items', 'I001'));
        $this->addToAssertionCount(1);
    }

    /** Nobody signed in (a command, a seeder, the portal), an administrator's own pages, no clinic: nothing. */
    public function test_only_a_persons_acts_in_a_clinic(): void
    {
        $this->activity->shouldNotReceive('record');

        $this->signedIn(null);
        $this->listener()->handleActed(new Acted('told_sms', 'appointments', 'A001'));

        $admin = new User;
        $admin->id = 1;
        $admin->is_admin = true;
        $this->signedIn($admin);
        $this->listener()->handleActed(new Acted('told_sms', 'appointments', 'A001'));

        $this->signedIn($this->user);
        Tenant::set(null);
        $this->listener()->handleActed(new Acted('told_sms', 'appointments', 'A001'));
        $this->addToAssertionCount(1);
    }

    /** An administrator viewing the account: written, and marked as support. */
    public function test_support_is_marked(): void
    {
        $this->signedIn($this->user, ['impersonator_id' => 1]);
        $this->activity->shouldReceive('record')->once()->with($this->user, true, 'file_added', 'patients', 'P001', null, 'Ακτινογραφία');

        $this->listener()->handleActed(new Acted('file_added', 'patients', 'P001', detail: 'Ακτινογραφία'));
        $this->addToAssertionCount(1);
    }
}
