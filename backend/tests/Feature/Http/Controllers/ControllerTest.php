<?php

namespace Tests\Feature\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Every API route is served by a controller built on the base Controller. */
class ControllerTest extends TestCase
{
    public function test_all_api_routes_use_app_controllers(): void
    {
        $apiRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/'));
        $this->assertGreaterThan(10, $apiRoutes->count());
        foreach ($apiRoutes as $route) {
            $class = $route->getControllerClass();
            $this->assertNotNull($class, $route->uri().' should use a controller');
            $this->assertTrue(is_subclass_of($class, Controller::class), "$class extends Controller");
        }
    }
}
