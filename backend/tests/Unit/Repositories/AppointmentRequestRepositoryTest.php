<?php

namespace Tests\Unit\Repositories;

use App\Repositories\AppointmentRequestRepository;
use App\Support\PortalOwner;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The appointment requests' queries, as prepared.
 *
 * This repository has both sides of the fence in it, so what is checked here
 * is that each side is narrowed by its own rule and never by the other's: the
 * owner's reads by the (clinic, owner) pairs their address resolved to —
 * **both** halves of every key — and the clinic's by App\Support\Tenant. An
 * owner who is nobody's client reads nothing rather than everything, which is
 * the one mistake this code could make.
 *
 * Nothing user-typed travels as anything but a binding, and no write goes
 * through a join.
 */
class AppointmentRequestRepositoryTest extends TestCase
{
    use CapturesQueries;

    private AppointmentRequestRepository $requests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requests = new AppointmentRequestRepository;
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', [
            (object) ['user_id' => 1, 'owner_id' => 'O001', 'clinic' => 'A', 'clinic_email' => 'a@example.com'],
            (object) ['user_id' => 7, 'owner_id' => 'O004', 'clinic' => 'B', 'clinic_email' => 'b@example.com'],
        ]);
    }

    private function nobody(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', []);
    }

    public function test_an_owners_requests_are_narrowed_by_both_halves_of_every_pair(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->forOwner($this->who(), null, 50));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `appointment_requests` as `r`', $sql);
        // The owner is carried by the join to patients, both halves of the link equal.
        $this->assertStringContainsString('inner join `patients` as `p` on `p`.`patient_id` = `r`.`patient_id` and `p`.`user_id` = `r`.`user_id`', $sql);
        // Each pair: the clinic **and** the owner.
        $this->assertStringContainsString('(`p`.`user_id` = ? and `p`.`owner_id` = ?)', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains('O001', $bindings);
        $this->assertContains('O004', $bindings);
    }

    public function test_one_pet_narrows_the_same_query_further(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->forOwner($this->who(), 'P003', 50));

        $this->assertStringContainsString('`r`.`patient_id` = ?', $this->sqlOf($queries));
        $this->assertContains('P003', $this->bindingsOf($queries));
    }

    /**
     * The one mistake this code could make. An empty set of pairs has to match
     * **nothing**: an empty nested where() adds no SQL at all, which would
     * hand the asker every practice's requests.
     */
    public function test_an_owner_nobody_lists_matches_nothing_rather_than_everything(): void
    {
        foreach ([
            fn () => $this->requests->forOwner($this->nobody(), null, 50),
            fn () => $this->requests->countPending($this->nobody()),
            fn () => $this->requests->findForOwner($this->nobody(), 'X001'),
        ] as $work) {
            $queries = $this->captureQueries($work);
            $this->assertStringContainsString('`p`.`user_id` = ?', $this->sqlOf($queries));
            $this->assertContains(-1, $this->bindingsOf($queries), 'no row can match: ids are positive');
        }
    }

    public function test_the_pending_count_is_that_owners_at_that_clinic_only(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->countPending($this->who()->at(7)));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('select count(*)', $sql);
        $this->assertStringContainsString('`r`.`status` = ?', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains('pending', $bindings);
        $this->assertContains('O004', $bindings);
        $this->assertNotContains('O001', $bindings, 'the other practice is not counted');
    }

    /**
     * The withdraw is a plain conditional UPDATE and not an update through the
     * join: being theirs is proved by the read before it, and 'pending' in the
     * where is what makes a second press change nothing.
     */
    public function test_withdrawing_is_one_conditional_update_with_no_join(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->withdraw(7, 'X001', '2026-11-16 09:00:00'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('update `appointment_requests` set', $sql);
        $this->assertStringNotContainsString('join', $sql);
        $this->assertStringContainsString('`user_id` = ? and `request_id` = ? and `status` = ?', $sql);
        $this->assertSame(['withdrawn', '2026-11-16 09:00:00', 7, 'X001', 'pending'], $this->bindingsOf($queries));
    }

    public function test_the_clinics_queue_is_its_own_tenants_soonest_first(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->pending(10));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`r`.`user_id` = ?', $sql);
        $this->assertStringContainsString('left join `patients` as `p`', $sql);
        $this->assertStringContainsString('left join `owners` as `o`', $sql);
        $this->assertStringContainsString('order by `r`.`preferred_date` asc', $sql);
        $this->assertContains(self::TENANT, $this->bindingsOf($queries));
    }

    /* ----------------------- an appointment's own side of the link [203] */

    public function test_one_animals_waiting_asks_are_its_own_tenants_and_its_own_pets(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->pendingForPatient('P001', 10));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`r`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`r`.`status` = ?', $sql);
        $this->assertStringContainsString('`r`.`patient_id` = ?', $sql);
        $this->assertContains('P001', $this->bindingsOf($queries));
        $this->assertContains(self::TENANT, $this->bindingsOf($queries));
    }

    /**
     * A request whose pet was deleted keeps the **name** and not the link, so
     * a null `patient_id` would match every other row that has lost its pet.
     * The empty code is refused before the query rather than bound into it.
     */
    public function test_no_pet_asks_nothing_at_all(): void
    {
        $this->assertSame([], $this->captureQueries(fn () => $this->requests->pendingForPatient('', 10)));
        $this->assertSame([], $this->requests->pendingForPatient('', 10));
    }

    public function test_what_an_appointment_was_booked_as_is_read_backwards_from_it(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->bookedAs('A014'));

        $sql = $this->sqlOf($queries);
        // The link lives on the request and nowhere else, so this is the only
        // way round there is: an appointment carries no column of its own.
        $this->assertStringContainsString('from `appointment_requests`', $sql);
        $this->assertStringContainsString('`r`.`appointment_id` = ?', $sql);
        $this->assertStringContainsString('`r`.`user_id` = ?', $sql);
        $this->assertContains('A014', $this->bindingsOf($queries));
    }

    public function test_an_appointment_with_no_code_is_not_asked_about_at_all(): void
    {
        $this->assertSame([], $this->captureQueries(fn () => $this->requests->bookedAs('')));
        $this->assertNull($this->requests->bookedAs(''));
    }

    /**
     * Answering carries the user copy of the appointment link
     * (App\Support\Tenant::links), which is what lets the database clear it if
     * that appointment is ever deleted — and is conditional on the request
     * still being pending.
     */
    public function test_answering_writes_the_link_with_its_user_copy_and_only_while_pending(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->answer('X001', 'booked', 'A014', '2026-11-16 09:00:00'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('update `appointment_requests` set', $sql);
        $this->assertStringContainsString('`appointment_user_id` = ?', $sql);
        $this->assertStringContainsString('`status` = ?', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains('A014', $bindings);
        $this->assertContains(self::TENANT, $bindings);
        $this->assertSame('pending', end($bindings), 'the last condition is that nobody has answered it yet');
    }

    public function test_declining_clears_the_appointment_link_and_its_user_copy(): void
    {
        $queries = $this->captureQueries(fn () => $this->requests->answer('X001', 'declined', null, '2026-11-16 09:00:00'));

        $bindings = $this->bindingsOf($queries);
        $this->assertContains('declined', $bindings);
        $this->assertContains(null, $bindings, 'the link and its user copy are both emptied');
    }
}
