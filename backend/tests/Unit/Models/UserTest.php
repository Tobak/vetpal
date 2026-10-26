<?php

namespace Tests\Unit\Models;

use App\Models\User;
use Laravel\Sanctum\HasApiTokens;
use Tests\TestCase;

class UserTest extends TestCase
{
    public function test_password_and_remember_token_are_never_serialised(): void
    {
        $user = new User(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret']);
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }

    public function test_only_name_email_locale_and_password_are_mass_assignable(): void
    {
        $this->assertSame(['name', 'email', 'locale', 'password'], (new User)->getFillable());
        $this->assertFalse((new User(['is_admin' => true]))->getAttribute('is_admin')); // not mass assignable: stays the default
    }

    public function test_password_is_hashed_when_set(): void
    {
        $user = new User(['password' => 'secret']);
        $this->assertNotSame('secret', $user->getAttributes()['password']);
        $this->assertTrue(password_verify('secret', $user->getAttributes()['password']));
    }

    public function test_supports_sanctum(): void
    {
        $this->assertContains(HasApiTokens::class, class_uses_recursive(User::class));
    }
}
