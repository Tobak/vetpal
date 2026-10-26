<?php

namespace Tests\Concerns;

use App\Support\Tenant;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Unit tests for repositories: run code in Laravel's "pretend" mode, where
 * queries are prepared but never sent to the database (reads return
 * nothing). Queries are recorded from the QueryExecuted event, i.e. as
 * prepared — SQL with ? placeholders plus the separate bindings — which
 * shows that user values only ever travel as bound parameters. Clinic
 * queries run for user TENANT, so each can be seen to be about that user's
 * records only.
 */
trait CapturesQueries
{
    /** The user (App\Support\Tenant) whose clinic the captured queries are about. */
    protected const TENANT = 7;

    /** @return array<int, array{query: string, bindings: array}> */
    protected function captureQueries(Closure $work, ?string $connection = null): array
    {
        $db = DB::connection($connection);
        $captured = [];
        $db->listen(function (QueryExecuted $e) use (&$captured, $db) {
            if ($e->connectionName === $db->getName()) {
                $captured[] = ['query' => $e->sql, 'bindings' => $e->bindings];
            }
        });
        $db->pretend(fn () => Tenant::act(self::TENANT, $work));

        return $captured;
    }

    /** All captured SQL as one string, for assertions on its shape. */
    protected function sqlOf(array $queries): string
    {
        return implode("\n", array_column($queries, 'query'));
    }

    /** All bindings of the captured queries. */
    protected function bindingsOf(array $queries): array
    {
        return array_merge([], ...array_column($queries, 'bindings'));
    }
}
