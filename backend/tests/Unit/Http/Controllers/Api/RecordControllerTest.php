<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Api\RecordController;
use App\Models\User;
use App\Services\NotifyService;
use App\Services\RecordService;
use App\Services\VetInviteService;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** The controller only maps HTTP to RecordService calls. */
class RecordControllerTest extends TestCase
{
    private MockInterface&RecordService $service;

    private MockInterface&NotifyService $notify;

    private RecordController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->service = Mockery::mock(RecordService::class);
        $this->notify = Mockery::mock(NotifyService::class);
        $this->controller = new RecordController;
    }

    public function test_index_reads_list_options_and_paging_from_the_query(): void
    {
        $request = Request::create('/api/records/patients', 'GET', ['q' => 'λ', 'offset' => '25', 'limit' => '10']);
        $opt = ['q' => 'λ', 'filters' => [], 'sort' => 'patient_id', 'dir' => 'asc'];
        $this->service->shouldReceive('listOptions')->once()->with('patients', $request->query())->andReturn($opt);
        $this->service->shouldReceive('list')->once()->with('patients', $opt, 25, 10)->andReturn(['data' => [], 'total' => 0, 'labels' => [], 'counts' => []]);

        $this->assertSame(['data' => [], 'total' => 0, 'labels' => [], 'counts' => [], 'options' => $opt], $this->controller->index($request, $this->service, 'patients')->getData(true));
    }

    public function test_index_defaults_to_the_first_page(): void
    {
        $this->service->shouldReceive('listOptions')->andReturn(['q' => '', 'filters' => [], 'sort' => 'owner_id', 'dir' => 'asc']);
        $this->service->shouldReceive('list')->once()->withArgs(fn ($t, $o, $offset, $limit) => $offset === 0 && $limit === RecordService::PAGE_SIZE)
            ->andReturn(['data' => [], 'total' => 0, 'labels' => [], 'counts' => []]);
        $this->controller->index(Request::create('/api/records/owners'), $this->service, 'owners');
    }

    public function test_show_store_update_destroy_delegate(): void
    {
        // No ?children=1: the row alone, which is what the background «has this
        // address been confirmed yet?» question asks for.
        $this->service->shouldReceive('show')->once()->with('owners', 'O001', false)->andReturn(['data' => ['owner_id' => 'O001'], 'labels' => []]);
        $this->assertSame('O001', $this->controller->show(Request::create('/api/records/owners/O001'), $this->service, 'owners', 'O001')
            ->getData(true)['data']['owner_id']);

        // With it: the counts a card's folding headlines are written from.
        $this->service->shouldReceive('show')->once()->with('owners', 'O001', true)
            ->andReturn(['data' => ['owner_id' => 'O001'], 'labels' => [], 'children' => ['patients' => 2]]);
        $this->assertSame(['patients' => 2], $this->controller->show(Request::create('/api/records/owners/O001?children=1'),
            $this->service, 'owners', 'O001')->getData(true)['children']);

        // A save that went through may still be worth a word (a room booked twice
        // over): the answer carries it, and an owner has nothing to say.
        $this->service->shouldReceive('warnings')->andReturn([])->byDefault();

        $this->service->shouldReceive('create')->once()->with('owners', ['name' => 'Νέος'])->andReturn(['id' => 'O002', 'data' => ['owner_id' => 'O002']]);
        $created = $this->controller->store(Request::create('/api/records/owners', 'POST', ['name' => 'Νέος']), $this->service, 'owners');
        $this->assertSame(201, $created->getStatusCode());
        // The message says what kind of record it was, not just "record".
        $this->assertSame('Owner created.', $created->getData(true)['message']);

        $this->service->shouldReceive('update')->once()->with('owners', 'O002', ['name' => 'Άλλος'])->andReturn(['owner_id' => 'O002', 'name' => 'Άλλος']);
        $updated = $this->controller->update(Request::create('/api/records/owners/O002', 'PUT', ['name' => 'Άλλος']), $this->service, 'owners', 'O002');
        $this->assertSame(['message' => 'Owner updated.', 'data' => ['owner_id' => 'O002', 'name' => 'Άλλος'], 'warnings' => []],
            $updated->getData(true));

        $this->service->shouldReceive('delete')->once()->with('owners', 'O002');
        $this->notify->shouldReceive('calledOff')->once()->andReturn(['sent' => [], 'unpaid' => false, 'failed' => [], 'sms_left' => null]);
        $this->assertSame(['message' => 'Owner deleted.', 'sent' => [], 'unpaid' => false, 'failed' => [], 'sms_left' => null],
            $this->controller->destroy($this->deleteRequest(), $this->service, $this->notify, $this->invites(), 'owners', 'O002')->getData(true));
    }

    public function test_service_exceptions_are_not_swallowed(): void
    {
        $this->service->shouldReceive('delete')->andThrow(new RecordException(['blocked'], 409));
        $this->expectException(RecordException::class);
        $this->controller->destroy($this->deleteRequest(), $this->service, $this->notify, $this->invites(), 'owners', 'O001');
    }

    /**
     * Deleting an appointment the owner has been told about: the row is read
     * while it is still there, the delete happens, and only then is the owner
     * told — in that order, so nothing is sent about a delete that failed.
     */
    public function test_destroy_tells_the_owner_after_the_delete_and_says_so(): void
    {
        $request = $this->deleteRequest('sms,email');
        $row = (object) ['due_at' => '2030-01-01 10:00:00'];
        $order = [];
        $this->notify->shouldReceive('before')->once()->with('appointments', 'A001')
            ->andReturnUsing(function () use (&$order, $row) {
                $order[] = 'read';

                return $row;
            });
        $this->service->shouldReceive('delete')->once()->with('appointments', 'A001')
            ->andReturnUsing(function () use (&$order) {
                $order[] = 'deleted';
            });
        $this->notify->shouldReceive('calledOff')->once()->with($request->user(), $row, 'sms,email')
            ->andReturnUsing(function () use (&$order) {
                $order[] = 'told';

                return ['sent' => ['sms', 'email'], 'unpaid' => false, 'failed' => [], 'sms_left' => 7];
            });

        $this->assertSame(['message' => 'Appointment deleted. SMS sent. 7 left. Email sent.',
            'sent' => ['sms', 'email'], 'unpaid' => false, 'failed' => [], 'sms_left' => 7],
            $this->controller->destroy($request, $this->service, $this->notify, $this->invites(), 'appointments', 'A001')->getData(true));
        $this->assertSame(['read', 'deleted', 'told'], $order);
    }

    /**
     * Nothing asked for: the row is never even read, so a delete of anything
     * else costs no extra query — an unexpected call to before() is what fails
     * this.
     */
    public function test_destroy_only_looks_up_a_row_it_was_asked_to_notify_about(): void
    {
        $this->notify->shouldReceive('calledOff')->once()->with(Mockery::any(), null, null)
            ->andReturn(['sent' => [], 'unpaid' => false, 'failed' => [], 'sms_left' => null]);
        $this->service->shouldReceive('delete')->once()->with('appointments', 'A001');
        $this->assertSame('Appointment deleted.',
            $this->controller->destroy($this->deleteRequest(), $this->service, $this->notify, $this->invites(), 'appointments', 'A001')->getData(true)['message']);
    }

    /**
     * An SMS there was nothing left to pay for is said plainly rather than
     * thrown: the record is already gone by then, and an error would claim
     * otherwise.
     */
    public function test_destroy_says_what_there_were_no_sms_left_for(): void
    {
        $this->notify->shouldReceive('before')->once()->andReturn((object) []);
        $this->notify->shouldReceive('calledOff')->once()->andReturn(['sent' => [], 'unpaid' => true, 'failed' => [], 'sms_left' => 0]);
        $this->service->shouldReceive('delete')->once()->with('appointments', 'A001');
        $this->assertSame('Appointment deleted. No SMS left to send. Order a package in your settings.',
            $this->controller->destroy($this->deleteRequest('sms'), $this->service, $this->notify, $this->invites(), 'appointments', 'A001')->getData(true)['message']);
    }

    /**
     * A delete request from a signed-in clinic, with the channels the question
     * picked in the query string — where the app puts them, and the only place
     * the controller reads them from.
     */
    private function deleteRequest(string $notify = ''): Request
    {
        $request = Request::create('/api/records/appointments/A001'.($notify === '' ? '' : '?notify='.urlencode($notify)), 'DELETE');
        $user = new User(['name' => 'Clinic']); // the same one every time it is asked for
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_options_and_next_id(): void
    {
        $this->service->shouldReceive('options')->once()->with('species')->andReturn([['id' => 'S001', 'label' => 'Σκύλος']]);
        $this->assertSame(['data' => [['id' => 'S001', 'label' => 'Σκύλος']]], $this->controller->options($this->service, 'species')->getData(true));

        $this->service->shouldReceive('nextId')->once()->with('species')->andReturn('S009');
        $this->assertSame(['id' => 'S009'], $this->controller->nextId($this->service, 'species')->getData(true));
    }

    /**
     * The vet's side of a delete [421]: asked about nothing here (no `vet=1`),
     * so it reads nothing and has nothing to send.
     *
     * @return MockInterface&VetInviteService
     */
    private function invites(): VetInviteService
    {
        /** @var MockInterface&VetInviteService $invites */
        $invites = Mockery::mock(VetInviteService::class);
        $invites->shouldNotReceive('before');
        $invites->shouldReceive('deleted')->with(Mockery::any(), null)->andReturn(null);

        return $invites;
    }
}
