<?php

namespace Tests\Unit\Models;

use App\Models\PortalUser;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * An owner's portal account. Not a clinic model: an auto-increment id and
 * timestamps like users, and nothing of a clinic's on it at all — what it may
 * read is worked out from its address on every request
 * (App\Support\PortalOwner).
 */
class PortalUserTest extends ModelTestCase
{
    public function test_its_own_table_and_an_ordinary_id(): void
    {
        $user = new PortalUser;

        $this->assertSame('portal_users', $user->getTable());
        $this->assertSame('id', $user->getKeyName());
        $this->assertTrue($user->getIncrementing());
        $this->assertTrue($user->usesTimestamps());
    }

    public function test_the_password_is_hashed_and_never_handed_out(): void
    {
        $user = new PortalUser(['name' => 'Μαρία', 'email' => 'maria@example.com', 'password' => 'Zymologist7-Owner']);

        $this->assertNotSame('Zymologist7-Owner', $user->password);
        $this->assertTrue(Hash::check('Zymologist7-Owner', $user->password));
        $this->assertArrayNotHasKey('password', $user->toArray());
    }

    public function test_nothing_of_a_clinics_can_be_mass_assigned(): void
    {
        $user = new PortalUser(['name' => 'Μαρία', 'email' => 'maria@example.com', 'id' => 7, 'clinic_id' => 3, 'is_admin' => true]);

        // Not even set on the model: nothing of a clinic's reaches the attributes.
        foreach (['id', 'clinic_id', 'is_admin'] as $theirs) {
            $this->assertArrayNotHasKey($theirs, $user->getAttributes());
        }
    }

    public function test_when_the_password_was_set_is_a_moment(): void
    {
        $user = new PortalUser(['password_set_at' => '2026-11-03 10:00:00']);

        $this->assertSame('2026-11-03 10:00:00', Carbon::parse($user->password_set_at)->format('Y-m-d H:i:s'));
    }
}
