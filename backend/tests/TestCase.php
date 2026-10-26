<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->guardTestDatabases();
    }

    /**
     * Tests empty and rebuild their databases (RefreshDatabase). Make sure
     * those are the test databases from .env.testing — never the app's own
     * (vetpal_next) or the original one (vetpal). Parallel runs
     * (php artisan test --parallel) use one copy per worker: *_test_test_N.
     */
    private function guardTestDatabases(): void
    {
        $databases = [
            config('database.connections.'.config('database.default').'.database'),
            config('database.connections.legacy.database'),
        ];
        if (! app()->environment('testing')
            || ! preg_match('/_test(_test_\d+)?$/', (string) $databases[0])
            || ! preg_match('/_test_legacy(_\d+)?$/', (string) $databases[1])) {
            throw new RuntimeException('Tests must run with .env.testing (APP_ENV=testing) on the *_test databases; got: '.implode(', ', $databases));
        }
    }
}
