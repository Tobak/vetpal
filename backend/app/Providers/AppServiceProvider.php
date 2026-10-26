<?php

namespace App\Providers;

use App\Services\RecordService;
use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request, so dropdown labels are cached for that request only.
        $this->app->scoped(RecordService::class);
        // Whose clinic queries are about: one per app instance (each request, each test).
        $this->app->scoped(Tenant::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Registry::checkIdentifiers();
    }
}
