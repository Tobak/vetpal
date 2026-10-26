<?php

namespace Tests\Feature\Models;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    public function test_stored_password_is_a_hash_that_logs_in(): void
    {
        User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass']);

        $this->assertNotSame('secret-pass', User::first()->getAuthPassword());
        $this->assertTrue(Auth::guard('web')->validate(['email' => 'a@example.com', 'password' => 'secret-pass']));
        $this->assertFalse(Auth::guard('web')->validate(['email' => 'a@example.com', 'password' => 'wrong']));
    }

    public function test_factory_makes_valid_users(): void
    {
        $user = User::factory()->create();
        $this->assertDatabaseHas('users', ['email' => $user->email]);
    }
}
