<?php

namespace Tests\Unit\Repositories;

use App\Repositories\PasswordResetRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * A clinic account's one-time password links, as prepared: the address and
 * the hash travel as bindings, and spending a link is the one conditional
 * statement that makes it work exactly once.
 */
class PasswordResetRepositoryTest extends TestCase
{
    use CapturesQueries;

    private PasswordResetRepository $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->links = new PasswordResetRepository;
    }

    public function test_an_account_is_found_by_its_address_as_a_binding(): void
    {
        $queries = $this->captureQueries(fn () => $this->links->accountFor('vet@example.com'));

        $this->assertStringContainsString('from `users`', $this->sqlOf($queries));
        $this->assertStringContainsString('`email` = ?', $this->sqlOf($queries));
        $this->assertSame(['vet@example.com'], $this->bindingsOf($queries));
    }

    public function test_a_link_is_found_by_the_hash_of_its_token(): void
    {
        $hash = hash('sha256', 'the-token');
        $queries = $this->captureQueries(fn () => $this->links->byToken($hash));

        $this->assertStringContainsString('from `password_reset_tokens`', $this->sqlOf($queries));
        $this->assertStringContainsString('`token` = ?', $this->sqlOf($queries));
        $this->assertSame([$hash], $this->bindingsOf($queries));
    }

    public function test_asking_again_replaces_the_live_link(): void
    {
        $queries = $this->captureQueries(fn () => $this->links->remember('vet@example.com', 'abc', '2026-11-20 10:00:00'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('insert into `password_reset_tokens`', $sql);
        $this->assertStringContainsString('on duplicate key update', $sql);
        $this->assertContains('vet@example.com', $this->bindingsOf($queries));
        $this->assertContains('abc', $this->bindingsOf($queries));
    }

    /** Spending it is one statement on the row still holding the hash: that is the lock. */
    public function test_spending_a_link_is_one_conditional_delete(): void
    {
        $queries = $this->captureQueries(fn () => $this->links->spend('abc'));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('delete from `password_reset_tokens` where `token` = ?', $this->sqlOf($queries));
        $this->assertSame(['abc'], $this->bindingsOf($queries));
    }
}
