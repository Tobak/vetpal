<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\QuickStartController;
use App\Models\User;
use App\Services\QuickStartService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class QuickStartControllerTest extends TestCase
{
    /** The lists are named in the request's own language: the page's flag. */
    public function test_state_and_add_read_the_requests_language(): void
    {
        app()->setLocale('es');
        $state = ['steps' => ['vets' => true], 'kits' => ['materials' => 3]];
        $service = Mockery::mock(QuickStartService::class);
        $service->shouldReceive('state')->once()->with('es', 9)->andReturn($state);
        $service->shouldReceive('add')->once()->with('services', 'es')->andReturn(15);
        $controller = new QuickStartController;

        $user = new User;
        $user->id = 9;
        $request = Request::create('/api/quick-start');
        $request->setUserResolver(fn () => $user);
        $this->assertSame($state, $controller->state($request, $service)->getData(true));
        $this->assertSame(['added' => 15], $controller->add($service, 'services')->getData(true));
    }

    /** Hidden and shown for the signed-in person, never anybody the body names. */
    public function test_hide_and_show_are_the_signed_in_persons(): void
    {
        $user = new User;
        $user->id = 9;
        $request = Request::create('/api/quick-start/hide', 'POST', ['id' => 1]);
        $request->setUserResolver(fn () => $user);
        $service = Mockery::mock(QuickStartService::class);
        $service->shouldReceive('hide')->once()->with(9, true);
        $service->shouldReceive('hide')->once()->with(9, false);
        $controller = new QuickStartController;

        $this->assertSame(['quick_start' => false], $controller->hide($request, $service)->getData(true));
        $this->assertSame(['quick_start' => true], $controller->show($request, $service)->getData(true));
    }
}
