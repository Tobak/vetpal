<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\ImportController;
use App\Services\ImportService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

/** ImportController passes the request on to ImportService; only strings and arrays get through. */
class ImportControllerTest extends TestCase
{
    public function test_analyze_hands_over_the_file(): void
    {
        $file = UploadedFile::fake()->create('clients.csv', 1);
        $service = Mockery::mock(ImportService::class);
        $service->shouldReceive('analyze')->once()->with(Mockery::on(fn ($f) => $f instanceof UploadedFile && $f->getClientOriginalName() === 'clients.csv'))
            ->andReturn(['token' => 't']);
        $request = Request::create('/api/import/analyze', 'POST', [], [], ['file' => $file]);

        $this->assertSame(['token' => 't'], (new ImportController)->analyze($request, $service)->getData(true));
    }

    public function test_run_passes_only_strings_and_a_mapping_array(): void
    {
        $service = Mockery::mock(ImportService::class);
        $service->shouldReceive('run')->once()->with('tok', 'owners', ['Name' => 'name'], '')->andReturn(['stats' => []]);
        $service->shouldReceive('run')->once()->with('', '', [], '')->andReturn(['stats' => []]);

        $controller = new ImportController;
        $controller->run(Request::create('/api/import/run', 'POST', ['token' => 'tok', 'table' => 'owners', 'mapping' => ['Name' => 'name']]), $service);
        $controller->run(Request::create('/api/import/run', 'POST', ['token' => ['x'], 'table' => 5, 'mapping' => 'name', 'remember_as' => ['y']]), $service);
    }
}
