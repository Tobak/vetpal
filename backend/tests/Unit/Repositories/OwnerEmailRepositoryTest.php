<?php

namespace Tests\Unit\Repositories;

use App\Repositories\OwnerEmailRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The shape of the queries behind an owner's email confirmation: the clinic's
 * own rows for everything the clinic does, and the one read that has to look
 * across every clinic — the link out of the owner's mail, which carries
 * nothing but its token.
 */
class OwnerEmailRepositoryTest extends TestCase
{
    use CapturesQueries;

    private OwnerEmailRepository $owners;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owners = new OwnerEmailRepository;
    }

    public function test_an_owner_is_read_within_the_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->owners->find("O001' OR '1'='1"));
        $this->assertStringContainsString('from `owners`', $this->sqlOf($q));
        $this->assertStringContainsString('`user_id` = ?', $this->sqlOf($q));
        $this->assertSame([self::TENANT, "O001' OR '1'='1"], $this->bindingsOf($q));
    }

    /**
     * The one query outside the tenant, and it has to be: whoever follows the
     * link is signed in to nothing, and codes repeat between clinics, so the
     * token is the only thing that can find the row. It is a read, the clinic
     * comes along with it, and the value is bound like any other.
     */
    public function test_a_token_is_looked_up_across_every_clinic_with_its_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->owners->byToken('a1b2'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('from `owners` as `o`', $sql);
        $this->assertStringContainsString('inner join `users` as `u` on `u`.`id` = `o`.`user_id`', $sql);
        $this->assertStringContainsString('`o`.`email_token` = ?', $sql);
        $this->assertStringNotContainsString('`o`.`user_id` = ?', $sql);
        $this->assertSame(['a1b2'], $this->bindingsOf($q));
        // What the message and the page it opens need, and nothing more.
        foreach (["coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`) as `clinic`",
            '`u`.`locale` as `clinic_locale`', '`o`.`email_token_for`'] as $column) {
            $this->assertStringContainsString($column, $sql);
        }
        // Never the hash of the pending link to anyone but us.
        $this->assertStringNotContainsString('`o`.`email_token` as', $sql);
    }

    public function test_the_clinic_a_message_goes_out_for_is_read_by_its_user(): void
    {
        $q = $this->captureQueries(fn () => $this->owners->clinic(42));
        // The clinic's own name where it has given one, the account's where it
        // has not [330]: resolved here, so every message reads the one name.
        $this->assertStringContainsString("select `email`, `locale`, coalesce(nullif(`clinic_name`, ''), `name`) as `name` "
            .'from `users` where `id` = ?', $this->sqlOf($q));
        $this->assertSame([42], $this->bindingsOf($q));
    }

    public function test_a_link_is_remembered_within_the_clinic(): void
    {
        $q = $this->captureQueries(fn () => $this->owners->setToken('O001', 'hash', 'maria@example.com', '2026-10-29 12:00:00'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('update `owners` set', $sql);
        $this->assertStringContainsString('`user_id` = ?', $sql);
        $this->assertSame(['hash', 'maria@example.com', '2026-10-29 12:00:00', self::TENANT, 'O001'], $this->bindingsOf($q));
    }

    /**
     * Confirming it spends the link in the same statement, and only for the
     * address the link was sent to — a changed email matches no row.
     */
    public function test_confirming_matches_the_address_and_clears_the_link_at_once(): void
    {
        $q = $this->captureQueries(fn () => $this->owners->confirm('O001', 'maria@example.com', '2026-10-29 12:00:00'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('`email_confirmed_as` = ?', $sql);
        $this->assertStringContainsString('`email_token` = ?', $sql);
        $this->assertStringContainsString('`email` = ?', $sql);
        $this->assertStringContainsString('`user_id` = ?', $sql);
        $this->assertSame(['maria@example.com', '2026-10-29 12:00:00', null, null, null, self::TENANT, 'O001', 'maria@example.com'],
            $this->bindingsOf($q));
    }
}
