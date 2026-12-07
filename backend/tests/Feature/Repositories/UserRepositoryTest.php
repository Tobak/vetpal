<?php

namespace Tests\Feature\Repositories;

use App\Repositories\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    /** A new account starts with the quick start showing; putting it away is that row's alone. */
    public function test_set_quick_start_hidden_puts_it_away_and_back(): void
    {
        $repo = new UserRepository;
        $user = $repo->create('A', 'a@example.com', 'secret-pass');
        $other = $repo->create('B', 'b@example.com', 'secret-pass');
        $hidden = fn (int $id): bool => (bool) DB::table('users')->where('id', $id)->value('quick_start_hidden');
        $this->assertFalse($hidden($user->id));

        $repo->setQuickStartHidden($user->id, true);
        $this->assertTrue($hidden($user->id));
        $this->assertFalse($hidden($other->id));

        $repo->setQuickStartHidden($user->id, false);
        $this->assertFalse($hidden($user->id));
    }
}
