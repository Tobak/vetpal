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

    /**
     * The account's own details and the practice's letterhead, and nothing that
     * decides what an account may see or has paid for: plan, active, is_admin
     * and clinic_id are set in the repository and never by mass assignment.
     */
    public function test_only_the_accounts_own_details_and_its_letterhead_are_mass_assignable(): void
    {
        $this->assertSame(['name', 'email', 'locale', 'password', 'address', 'town', 'postal_code', 'phone', 'vat_number'],
            (new User)->getFillable());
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

    /**
     * Which clinic a user works in — the id App\Http\Middleware\UseTenant
     * hands the tenant, so it decides what every query can see. Without a
     * clinic_id they are a clinic of their own, which every account is.
     */
    public function test_a_user_without_a_clinic_is_their_own(): void
    {
        $user = new User;
        $user->id = 7;

        $this->assertSame(7, $user->clinicId());
        $this->assertTrue($user->isOwner());
        $this->assertSame($user, $user->clinicRow());
    }

    public function test_a_colleague_works_in_the_clinic_that_invited_them(): void
    {
        $user = new User;
        $user->id = 9;
        $user->clinic_id = 7;

        $this->assertSame(7, $user->clinicId());
        $this->assertFalse($user->isOwner());
    }

    /** It decides what an account can see, so it is never taken from a request. */
    public function test_the_clinic_is_not_mass_assignable(): void
    {
        $this->assertNotContains('clinic_id', (new User)->getFillable());
        $this->assertNull((new User(['clinic_id' => 7]))->getAttribute('clinic_id'));
    }
}
