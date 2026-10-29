<?php

namespace Tests;

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->guardTestDatabases();
        $this->dontAskAboutBreaches();
    }

    /**
     * App\Support\PasswordPolicy refuses a password that has turned up in a
     * known breach, which means asking haveibeenpwned.com. Tests answer that
     * every password is fine instead, so none of them reaches the network and
     * none depends on it; the refusal itself is checked by binding a verifier
     * that says the opposite (ProfileControllerTest).
     */
    protected function dontAskAboutBreaches(): void
    {
        $this->app->bind(UncompromisedVerifier::class, fn () => new class implements UncompromisedVerifier
        {
            public function verify($data): bool
            {
                return true;
            }
        });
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
