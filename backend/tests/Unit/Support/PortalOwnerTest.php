<?php

namespace Tests\Unit\Support;

use App\Support\PortalOwner;
use Tests\TestCase;

/**
 * Who a portal reader is in the clinics' own terms: the (clinic, owner) pairs
 * carrying their address, which is what every query the portal makes is
 * narrowed to.
 */
class PortalOwnerTest extends TestCase
{
    /**
     * @param  array<int, array{0: int, 1: string, 2: string, 3?: string}>  $rows
     *                                                                             [clinic id, owner code, clinic name, the name that clinic has for them]
     */
    private function who(string $email, array $rows): PortalOwner
    {
        return PortalOwner::of($email, array_map(fn (array $r) => (object) [
            'user_id' => $r[0], 'owner_id' => $r[1], 'clinic' => $r[2], 'clinic_email' => 'clinic@example.com',
            'clinic_phone' => $r[0] === 1 ? ' 2101234567 ' : '', 'clinic_address' => $r[0] === 1 ? 'Οδός 1' : null,
            'clinic_town' => $r[0] === 1 ? 'Αθήνα' : null, 'clinic_postal_code' => null,
            'name' => $r[3] ?? 'Μαρία Παπαδοπούλου',
        ], $rows));
    }

    public function test_the_address_is_kept_as_it_is_stored(): void
    {
        $this->assertSame('maria@example.com', $this->who('  Maria@Example.COM ', [])->email);
    }

    public function test_nobody_listing_the_address_is_empty(): void
    {
        $this->assertTrue($this->who('maria@example.com', [])->isEmpty());
        $this->assertSame([], $this->who('maria@example.com', [])->pairs());
        $this->assertSame([], $this->who('maria@example.com', [])->clinics());
    }

    public function test_the_pairs_are_what_a_query_is_narrowed_to(): void
    {
        $who = $this->who('maria@example.com', [[1, 'O001', 'A'], [7, 'O004', 'B']]);

        $this->assertFalse($who->isEmpty());
        $this->assertSame([
            ['user_id' => 1, 'owner_id' => 'O001'],
            ['user_id' => 7, 'owner_id' => 'O004'],
        ], $who->pairs());
    }

    public function test_which_owner_they_are_at_a_clinic(): void
    {
        $who = $this->who('maria@example.com', [[1, 'O001', 'A'], [7, 'O004', 'B']]);

        $this->assertSame('O001', $who->ownerAt(1));
        $this->assertSame('O004', $who->ownerAt(7));
        $this->assertNull($who->ownerAt(99), 'no client of a clinic that does not list them');
    }

    /**
     * And what each clinic calls them: a sheet printed from a practice's
     * records is headed with the name that practice holds, which is not
     * always the one the next practice holds.
     */
    public function test_the_name_each_clinic_has_for_them(): void
    {
        $who = $this->who('maria@example.com', [[1, 'O001', 'A', 'Μαρία Παπαδοπούλου'], [7, 'O004', 'B', 'Μ. Παπαδοπούλου']]);

        $this->assertSame('Μαρία Παπαδοπούλου', $who->nameAt(1));
        $this->assertSame('Μ. Παπαδοπούλου', $who->nameAt(7));
        $this->assertNull($who->nameAt(99), 'no client of a clinic that does not list them');
    }

    public function test_one_clinic_alone_for_a_page_about_one_record(): void
    {
        $who = $this->who('maria@example.com', [[1, 'O001', 'A'], [7, 'O004', 'B']]);

        $this->assertSame([['user_id' => 7, 'owner_id' => 'O004']], $who->at(7)->pairs());
        // A clinic they are no client of narrows to nothing at all, which matches no row.
        $this->assertTrue($who->at(99)->isEmpty());
        $this->assertSame('maria@example.com', $who->at(99)->email);
    }

    public function test_the_clinics_are_named_once_each(): void
    {
        // Two owner rows at one clinic (a duplicate the clinic has not merged yet).
        $who = $this->who('maria@example.com', [[1, 'O001', 'A'], [1, 'O009', 'A'], [7, 'O004', 'B']]);

        $this->assertSame([
            // How to reach each, trimmed; what a clinic has not filled in is null.
            ['id' => 1, 'name' => 'A', 'email' => 'clinic@example.com',
                'phone' => '2101234567', 'address' => 'Οδός 1', 'town' => 'Αθήνα', 'postal_code' => null],
            ['id' => 7, 'name' => 'B', 'email' => 'clinic@example.com',
                'phone' => null, 'address' => null, 'town' => null, 'postal_code' => null],
        ], $who->clinics());
        // Both rows still count as theirs, so both are read.
        $this->assertCount(3, $who->pairs());
    }
}
