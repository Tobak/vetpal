<?php

namespace Tests\Feature\Repositories;

use App\Repositories\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_and_exists_by_email(): void
    {
        $repo = new UserRepository;
        $this->assertFalse($repo->existsByEmail('a@example.com'));

        $user = $repo->create('Administrator', 'a@example.com', 'secret-pass');
        $this->assertTrue($repo->existsByEmail('a@example.com'));
        $this->assertFalse($repo->existsByEmail('b@example.com'));
        $this->assertNotSame('secret-pass', $user->getAuthPassword());
        $this->assertDatabaseHas('users', ['email' => 'a@example.com', 'name' => 'Administrator']);
    }
}
