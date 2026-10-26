<?php

namespace Tests\Unit\Repositories;

use App\Repositories\LegacyRepository;
use ArrayObject;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class LegacyRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_reads_only_from_the_legacy_connection_in_order_and_in_chunks(): void
    {
        $chunks = new ArrayObject;
        $legacy = $this->captureQueries(
            fn () => (new LegacyRepository)->eachChunk('owners', ['owner_id', 'name'], 'owner_id', 500, fn (array $rows) => $chunks->append($rows)),
            'legacy',
        );
        $this->assertStringContainsString('select `owner_id`, `name` from `owners` order by `owner_id` asc limit 500 offset 0', $this->sqlOf($legacy));
        $this->assertCount(0, $chunks, 'no rows in pretend mode');

        // Nothing is read from (or written to) the app's own connection. (Both connections
        // pretend here, so the legacy query isn't sent anywhere either.)
        $appConnection = $this->captureQueries(fn () => $this->captureQueries(
            fn () => (new LegacyRepository)->eachChunk('owners', ['owner_id'], 'owner_id', 10, fn () => null), 'legacy'));
        $this->assertSame([], $appConnection);
    }
}
