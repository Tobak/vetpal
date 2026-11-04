<?php

namespace Tests\Unit\Repositories;

use App\Repositories\PortalLinkRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The portal's accounts and its one-time links, as prepared. There is no
 * clinic in any of it (App\Support\Tenant has no part here), so what matters
 * is that the address and the hash travel as bindings and that spending a
 * link is the one conditional statement that makes it work exactly once.
 */
class PortalLinkRepositoryTest extends TestCase
{
    use CapturesQueries;

    private PortalLinkRepository $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->links = new PortalLinkRepository;
    }

    public function test_an_account_is_found_by_its_address_as_a_binding(): void
    {
        $queries = $this->captureQueries(fn () => $this->links->byEmail('maria@example.com'));

        $this->assertStringContainsString('from `portal_users`', $this->sqlOf($queries));
        $this->assertStringContainsString('`email` = ?', $this->sqlOf($queries));
        $this->assertSame(['maria@example.com'], $this->bindingsOf($queries));
    }

    public function test_a_link_is_found_by_the_hash_of_its_token(): void
    {
        $hash = hash('sha256', 'the-token');
        $queries = $this->captureQueries(fn () => $this->links->byToken($hash));

        $this->assertStringContainsString('from `portal_links`', $this->sqlOf($queries));
        $this->assertStringContainsString('`token` = ?', $this->sqlOf($queries));
        $this->assertSame([$hash], $this->bindingsOf($queries));
    }

    public function test_asking_again_replaces_the_live_link(): void
    {
        $queries = $this->captureQueries(fn () => $this->links->remember('maria@example.com', 'abc', '2026-11-03 10:00:00'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('insert into `portal_links`', $sql);
        $this->assertStringContainsString('on duplicate key update', $sql);
        $this->assertContains('maria@example.com', $this->bindingsOf($queries));
        $this->assertContains('abc', $this->bindingsOf($queries));
    }

    /** Spending it is one statement on a row whose token is still there: that is the lock. */
    public function test_spending_a_link_is_one_conditional_update(): void
    {
        $queries = $this->captureQueries(fn () => $this->links->spend(3, '2026-11-03 10:00:00'));

        $this->assertCount(1, $queries);
        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('update `portal_links`', $sql);
        $this->assertStringContainsString('`id` = ?', $sql);
        $this->assertStringContainsString('`token` is not null', $sql);
        $this->assertStringContainsString('`token` = ?', $sql); // set to null
    }

    public function test_an_orphan_is_one_whose_address_no_clinic_lists(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->links->deleteOrphans()));

        $this->assertStringContainsString('`email` not in (select `email` from `owners` where `email` is not null)', $sql);
    }
}
