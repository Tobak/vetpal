<?php

namespace Tests\Unit\Repositories;

use App\Repositories\ClinicInvitationRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The shape of the queries behind a clinic's invitations: every one of them
 * scoped to the clinic it is for, and the one read that has to look across
 * every clinic — the link out of the invited person's mail, which carries
 * nothing but its token.
 *
 * This table is about accounts rather than about a clinic's records, so it
 * does not go through App\Support\Tenant; the clinic is passed in instead,
 * and these tests are what keeps that honest.
 */
class ClinicInvitationRepositoryTest extends TestCase
{
    use CapturesQueries;

    private ClinicInvitationRepository $invitations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invitations = new ClinicInvitationRepository;
    }

    public function test_the_waiting_invitations_are_one_clinics_own(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->pending(7));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('from `clinic_invitations`', $sql);
        $this->assertStringContainsString('`user_id` = ?', $sql);
        $this->assertStringContainsString('`accepted_at` is null', $sql);
        $this->assertSame([7], $this->bindingsOf($q));
    }

    public function test_one_invitation_is_read_within_its_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->find(7, 42));
        $this->assertStringContainsString('`user_id` = ?', $this->sqlOf($q));
        $this->assertSame([7, 42], $this->bindingsOf($q));
    }

    /**
     * The one query outside the clinic, and it has to be: whoever follows the
     * link has no account here at all, so the token is the only thing that
     * can find the row. It is a read, the clinic comes along with it, and the
     * value is bound like any other.
     */
    public function test_a_token_is_looked_up_across_every_clinic_with_its_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->byToken("a1b2' OR '1'='1"));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('from `clinic_invitations` as `i`', $sql);
        $this->assertStringContainsString('inner join `users` as `u`', $sql);
        $this->assertStringContainsString('`i`.`token` = ?', $sql);
        $this->assertStringNotContainsString('`i`.`user_id` = ?', $sql);
        $this->assertSame(["a1b2' OR '1'='1"], $this->bindingsOf($q));
        $this->assertStringNotContainsString("OR '1'='1", str_replace('?', '', $sql));
        // The practice by the name it calls itself [330]: whoever reads the
        // invitation is being asked into a clinic, not into an account.
        $this->assertStringContainsString("coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`) as `clinic`", $sql);
    }

    public function test_a_link_is_remembered_for_its_clinic_and_address(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->remember(7, 'nurse@example.com', 'hash', '2026-10-30 10:00:00'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('insert into `clinic_invitations`', $sql);
        $this->assertStringContainsString('on duplicate key update', $sql);
        $this->assertContains(7, $this->bindingsOf($q));
        $this->assertContains('nurse@example.com', $this->bindingsOf($q));
        $this->assertContains('hash', $this->bindingsOf($q));
    }

    /** Sent from a vet's card [441]: the vet goes with it, bound like the rest. */
    public function test_a_link_remembers_the_vet_it_was_sent_for(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->remember(7, 'nurse@example.com', 'hash', '2026-10-30 10:00:00', 'V001'));

        $this->assertStringContainsString('`veterinarian_id` = values(`veterinarian_id`)', $this->sqlOf($q));
        $this->assertContains('V001', $this->bindingsOf($q));
    }

    public function test_the_invitation_for_an_address_is_this_clinics_and_unanswered(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->pendingFor(7, "a@example.com' --"));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('`accepted_at` is null', $sql);
        $this->assertSame([7, "a@example.com' --"], $this->bindingsOf($q));
    }

    /** Spending it is one statement, and only touches a row whose token is still there. */
    public function test_a_link_is_spent_in_one_statement(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->spend(42, '2026-10-30 10:00:00'));
        $sql = $this->sqlOf($q);
        $this->assertCount(1, $q);
        $this->assertStringContainsString('update `clinic_invitations`', $sql);
        $this->assertStringContainsString('`token` is not null', $sql);
        $this->assertContains(42, $this->bindingsOf($q));
    }

    public function test_an_invitation_is_only_deleted_within_its_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->delete(7, 42));
        $this->assertStringContainsString('`user_id` = ?', $this->sqlOf($q));
        $this->assertSame([7, 42], $this->bindingsOf($q));
    }

    public function test_an_address_is_only_forgotten_within_its_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->invitations->forget(7, 'nurse@example.com'));
        $this->assertStringContainsString('`user_id` = ?', $this->sqlOf($q));
        $this->assertSame([7, 'nurse@example.com'], $this->bindingsOf($q));
    }
}
