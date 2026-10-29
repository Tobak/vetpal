<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\VisitController;
use App\Services\VisitService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class VisitControllerTest extends TestCase
{
    public function test_passes_the_fields_apart_from_the_materials(): void
    {
        $service = Mockery::mock(VisitService::class);
        $service->shouldReceive('save')->once()->with(null, ['visit_date' => '2026-10-20'], [['product_id' => 'M001']])
            ->andReturn(['id' => 'H001', 'data' => ['record_id' => 'H001']]);
        $service->shouldReceive('save')->once()->with('H001', ['visit_date' => '2026-10-21'], null)
            ->andReturn(['id' => 'H001', 'data' => ['record_id' => 'H001']]);
        $controller = new VisitController;

        $created = $controller->store(Request::create('/api/visits', 'POST', ['visit_date' => '2026-10-20', 'materials' => [['product_id' => 'M001']]]), $service);
        $this->assertSame(201, $created->getStatusCode());
        // A visit is a clinical history entry, and the message says so.
        $this->assertSame('Clinical History H001 created.', $created->getData(true)['message']);

        $updated = $controller->update(Request::create('/api/visits/H001', 'PUT', ['visit_date' => '2026-10-21']), $service, 'H001');
        $this->assertSame(['record_id' => 'H001'], $updated->getData(true)['data']);
    }
}
