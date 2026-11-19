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
        $this->assertSame(['name', 'nickname', 'email', 'locale', 'password', 'clinic_name', 'address', 'town', 'postal_code', 'phone', 'vat_number'],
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

    /**
     * The letterhead every sheet the app prints heads itself with — the
     * prescription, the statements an owner signs, an animal's history — read
     * in one place so no two of them can disagree (App\Services\PrescriptionService,
     * App\Services\DocumentService). A line the practice has not filled in is
     * null and is simply absent from the paper, never printed blank.
     */
    public function test_the_letterhead_is_the_practices_five_columns_with_its_name_and_address(): void
    {
        $clinic = (new User)->forceFill(['name' => 'Κτηνιατρείο Αθηνών', 'email' => 'vet@example.com',
            'address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα', 'postal_code' => '11473',
            'phone' => '2106543210', 'vat_number' => '094014249']);

        $this->assertSame([
            'name' => 'Κτηνιατρείο Αθηνών', 'address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα',
            'postal_code' => '11473', 'phone' => '2106543210', 'vat_number' => '094014249',
            'email' => 'vet@example.com',
        ], $clinic->letterhead());

        // `name` here is the account's, which is what the practice falls back
        // to while it has not given a name of its own [330].
        $bare = (new User)->forceFill(['name' => 'Κτηνιατρείο', 'email' => 'vet@example.com']);
        $this->assertSame(['name', 'address', 'town', 'postal_code', 'phone', 'vat_number', 'email'],
            array_keys($bare->letterhead()));
        $this->assertNull($bare->letterhead()['address']);
    }

    /**
     * What the practice is called [330]: its own name where it has given one,
     * and the name on the account where it has not — which is every clinic
     * that opened an account while `name` was «your name or the clinic's» and
     * the only name there was. A name of spaces is no name.
     */
    public function test_the_clinic_is_named_by_its_own_name_falling_back_to_the_accounts(): void
    {
        $named = (new User)->forceFill(['name' => 'Μαρία Παπαδοπούλου', 'clinic_name' => 'Κτηνιατρείο Λευκός']);
        $this->assertSame('Κτηνιατρείο Λευκός', $named->clinicName());
        $this->assertSame('Κτηνιατρείο Λευκός', $named->letterhead()['name']);

        foreach ([null, '', '   '] as $nothing) {
            $plain = (new User)->forceFill(['name' => 'Κτηνιατρείο Αθηνών', 'clinic_name' => $nothing]);
            $this->assertSame('Κτηνιατρείο Αθηνών', $plain->clinicName());
        }
        // And trimmed, like every other name the app stores.
        $this->assertSame('Λευκός', (new User)->forceFill(['name' => 'A', 'clinic_name' => '  Λευκός '])->clinicName());
    }

    /**
     * The same rule as SQL, for the reads that name a clinic without loading
     * it (the portal's practices, an owner's push, an invitation): every
     * identifier in it is written in the model, which is what makes it safe
     * to hand to selectRaw.
     */
    public function test_the_same_rule_is_available_as_sql(): void
    {
        $this->assertSame("coalesce(nullif(`clinic_name`, ''), `name`)", User::nameSql());
        $this->assertSame("coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`)", User::nameSql('u'));
    }

    /** It decides what an account can see, so it is never taken from a request. */
    public function test_the_clinic_is_not_mass_assignable(): void
    {
        $this->assertNotContains('clinic_id', (new User)->getFillable());
        $this->assertNull((new User(['clinic_id' => 7]))->getAttribute('clinic_id'));
    }
}
