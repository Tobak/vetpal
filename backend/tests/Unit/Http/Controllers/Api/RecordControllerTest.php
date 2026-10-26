<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Api\RecordController;
use App\Services\RecordService;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** The controller only maps HTTP to RecordService calls. */
class RecordControllerTest extends TestCase
{
    private MockInterface&RecordService $service;

    private RecordController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->service = Mockery::mock(RecordService::class);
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
        $this->service->shouldReceive('show')->once()->with('owners', 'O001')->andReturn(['data' => ['owner_id' => 'O001'], 'labels' => []]);
        $this->assertSame('O001', $this->controller->show($this->service, 'owners', 'O001')->getData(true)['data']['owner_id']);

        $this->service->shouldReceive('create')->once()->with('owners', ['name' => 'Νέος'])->andReturn(['id' => 'O002', 'data' => ['owner_id' => 'O002']]);
        $created = $this->controller->store(Request::create('/api/records/owners', 'POST', ['name' => 'Νέος']), $this->service, 'owners');
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('Record O002 created.', $created->getData(true)['message']);

        $this->service->shouldReceive('update')->once()->with('owners', 'O002', ['name' => 'Άλλος'])->andReturn(['owner_id' => 'O002', 'name' => 'Άλλος']);
        $updated = $this->controller->update(Request::create('/api/records/owners/O002', 'PUT', ['name' => 'Άλλος']), $this->service, 'owners', 'O002');
        $this->assertSame(['message' => 'Record updated.', 'data' => ['owner_id' => 'O002', 'name' => 'Άλλος']], $updated->getData(true));

        $this->service->shouldReceive('delete')->once()->with('owners', 'O002');
        $this->assertSame(['message' => 'Record deleted.'], $this->controller->destroy($this->service, 'owners', 'O002')->getData(true));
    }

    public function test_service_exceptions_are_not_swallowed(): void
    {
        $this->service->shouldReceive('delete')->andThrow(new RecordException(['blocked'], 409));
        $this->expectException(RecordException::class);
        $this->controller->destroy($this->service, 'owners', 'O001');
    }

    public function test_options_and_next_id(): void
    {
        $this->service->shouldReceive('options')->once()->with('species')->andReturn([['id' => 'S001', 'label' => 'Σκύλος']]);
        $this->assertSame(['data' => [['id' => 'S001', 'label' => 'Σκύλος']]], $this->controller->options($this->service, 'species')->getData(true));

        $this->service->shouldReceive('nextId')->once()->with('species')->andReturn('S009');
        $this->assertSame(['id' => 'S009'], $this->controller->nextId($this->service, 'species')->getData(true));
    }
}
