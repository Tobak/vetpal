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

    public function test_create_stores_a_hashed_password(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->create('A', 'a@example.com', 'secret'));
        $this->assertStringContainsString('insert into `users`', $this->sqlOf($q));
        $bindings = $this->bindingsOf($q);
        $this->assertNotContains('secret', $bindings);
        $this->assertNotEmpty(array_filter($bindings, fn ($b) => is_string($b) && password_verify('secret', $b)));
    }
}
