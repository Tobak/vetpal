<?php

namespace Tests;

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Concerns\RecordsPushes;

abstract class TestCase extends BaseTestCase
{
    use RecordsPushes;

    protected function setUp(): void
    {
        $this->migratingAlone(fn () => parent::setUp());
        $this->guardTestDatabases();
        $this->dontAskAboutBreaches();
        $this->recordPushes();
    }

    /**
     * The first test of a process builds its schema (RefreshDatabase runs
     * migrate:fresh once). Under `--parallel` every worker does that at the
     * same moment, and MariaDB deadlocks on its own dictionary while several
     * `alter table ... add constraint ... foreign key` statements run at once
     * (error 1213, a different table each run). The workers have a database
     * each, so only the building has to take turns: the first one through
     * holds a lock file until its schema is up, the rest wait their turn and
     * then run free.
     */
    private function migratingAlone(callable $setUp): void
    {
        if (RefreshDatabaseState::$migrated) {
            $setUp();

            return;
        }

        $lock = fopen(sys_get_temp_dir().'/vetpal-test-migrate.lock', 'c');
        if ($lock === false) {
            $setUp();

            return;
        }

        try {
            flock($lock, LOCK_EX);
            $setUp();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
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
