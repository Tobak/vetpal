<?php

namespace Tests\Unit\Repositories;

use App\Repositories\UserRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class UserRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_exists_by_email_binds_the_email(): void
    {
        $q = $this->captureQueries(fn () => $this->assertFalse((new UserRepository)->existsByEmail("a@example.com' --")));
        $this->assertStringContainsString('`email` = ?', $this->sqlOf($q));
        $this->assertSame(["a@example.com' --"], $this->bindingsOf($q));
    }

    /**
     * The session a person signed in on [285]: one column of one row, written
     * straight — no fillable list, no timestamp, no event — and the id bound
     * like every other value here.
     */
    public function test_stamp_session_writes_the_one_column(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->stampSession(7, "sess' --"));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('update `users` set `session_id` = ?', $sql);
        $this->assertStringContainsString('`id` = ?', $sql);
        $this->assertStringNotContainsString('updated_at', $sql);
        $this->assertSame(["sess' --", 7], $this->bindingsOf($q));
    }

    /** The quick start put away: the person's own row, one column, the id bound. */
    public function test_set_quick_start_hidden_writes_the_one_column(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->setQuickStartHidden(7, true));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('update `users` set `quick_start_hidden` = ?', $sql);
        $this->assertStringNotContainsString('updated_at', $sql);
        $this->assertSame([true, 7], $this->bindingsOf($q));
    }

    public function test_create_stores_a_hashed_password(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->create('A', 'a@example.com', 'secret'));
        $this->assertStringContainsString('insert into `users`', $this->sqlOf($q));
        $bindings = $this->bindingsOf($q);
        $this->assertNotContains('secret', $bindings);
        $this->assertNotEmpty(array_filter($bindings, fn ($b) => is_string($b) && password_verify('secret', $b)));
    }

    /** Who signs in as a vet [441]: the account holder or a colleague of theirs, never another clinic's. */
    public function test_by_vet_reads_this_clinics_people_only(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->byVet(7, "V001' --"));

        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('((`id` = ? and `clinic_id` is null) or `clinic_id` = ?)', $sql);
        $this->assertStringContainsString('`veterinarian_id` = ?', $sql);
        $this->assertSame([7, 7, "V001' --"], $this->bindingsOf($q));
    }

    /** One login per vet: whoever else was the vet stops being it, in the same clinic only. */
    public function test_set_vet_clears_the_vet_from_the_others_first(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->setVet(7, 9, 'V001'));

        $updates = array_values(array_filter($q, fn ($x) => str_starts_with($x['query'], 'update')));
        $this->assertCount(2, $updates);
        // Each is: the new value, updated_at, then the clinic twice and the row.
        $this->assertNull($updates[0]['bindings'][0]);
        $this->assertSame([7, 7, 'V001'], array_slice($updates[0]['bindings'], -3));
        $this->assertSame('V001', $updates[1]['bindings'][0]);
        $this->assertSame([7, 7, 9], array_slice($updates[1]['bindings'], -3));
    }

    public function test_member_by_email_binds_the_address(): void
    {
        $q = $this->captureQueries(fn () => (new UserRepository)->memberByEmail(7, "a@example.com' --"));

        $this->assertSame([7, 7, "a@example.com' --"], $this->bindingsOf($q));
    }
}
