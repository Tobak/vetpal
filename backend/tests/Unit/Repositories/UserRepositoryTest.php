<?php

namespace Tests\Unit\Repositories;

use App\Repositories\UserRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class UserRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_exists_by_email_binds_the_email(): void
    {
        $q = $this->captureQueries(fn () => $this->assertFalse((new UserRepository)->existsByEmail("a@example.com' --")));
        $this->assertStringContainsString('`email` = ?', $this->sqlOf($q));
        $this->assertSame(["a@example.com' --"], $this->bindingsOf($q));
    }

    /**
     * The session a person signed in on [285]: one column of one row, written
     * straight — no fillable list, no timestamp, no event — and the id bound
     * like every other value here.
     */
    public function test_stamp_session_writes_the_one_column(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->stampSession(7, "sess' --"));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('update `users` set `session_id` = ?', $sql);
        $this->assertStringContainsString('`id` = ?', $sql);
        $this->assertStringNotContainsString('updated_at', $sql);
        $this->assertSame(["sess' --", 7], $this->bindingsOf($q));
    }

    public function test_create_stores_a_hashed_password(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->create('A', 'a@example.com', 'secret'));
        $this->assertStringContainsString('insert into `users`', $this->sqlOf($q));
        $bindings = $this->bindingsOf($q);
        $this->assertNotContains('secret', $bindings);
        $this->assertNotEmpty(array_filter($bindings, fn ($b) => is_string($b) && password_verify('secret', $b)));
    }
}
