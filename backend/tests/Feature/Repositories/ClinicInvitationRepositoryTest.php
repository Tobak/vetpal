<?php

namespace Tests\Feature\Repositories;

use App\Repositories\ClinicInvitationRepository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A clinic's invitations against the real database: what each query really does. */
class ClinicInvitationRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ClinicInvitationRepository $invitations;

    private int $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->clinic = (int) $this->user->id;
        $this->invitations = new ClinicInvitationRepository;
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    public function test_a_link_is_remembered_and_found_by_its_token(): void
    {
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-1', $this->now());

        $found = $this->invitations->byToken('hash-1');
        $this->assertNotNull($found);
        $this->assertSame('nurse@example.com', $found->email);
        $this->assertSame($this->clinic, (int) $found->user_id);
        // The clinic comes with it, so the page can say who is asking.
        $this->assertSame($this->user->name, $found->clinic);
    }

    public function test_asking_the_same_address_again_replaces_the_token(): void
    {
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-1', $this->now());
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-2', $this->now());

        $this->assertNull($this->invitations->byToken('hash-1'), 'the first link still works');
        $this->assertNotNull($this->invitations->byToken('hash-2'));
        $this->assertSame(1, DB::table('clinic_invitations')->count(), 'one live invitation per address');
    }

    public function test_a_link_is_spent_once_and_once_only(): void
    {
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-1', $this->now());
        $id = (int) DB::table('clinic_invitations')->value('id');

        $this->assertTrue($this->invitations->spend($id, $this->now()));
        $this->assertFalse($this->invitations->spend($id, $this->now()), 'spent twice');
        $this->assertNull($this->invitations->byToken('hash-1'));
    }

    /**
     * The token is the whole of a public request, so the database itself
     * refuses the same one twice — checked with a plain insert, remember()
     * going through ON DUPLICATE KEY UPDATE.
     */
    public function test_a_token_belongs_to_one_row_only(): void
    {
        $other = $this->otherClinic();
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-1', $this->now());

        $this->expectException(QueryException::class);
        DB::table('clinic_invitations')->insert(['user_id' => $other->id, 'email' => 'someone@example.com',
            'token' => 'hash-1', 'token_at' => $this->now(), 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    public function test_two_clinics_may_invite_the_same_address(): void
    {
        $other = $this->otherClinic();
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-1', $this->now());
        $this->invitations->remember((int) $other->id, 'nurse@example.com', 'hash-2', $this->now());

        $this->assertSame($this->clinic, (int) $this->invitations->byToken('hash-1')->user_id);
        $this->assertSame((int) $other->id, (int) $this->invitations->byToken('hash-2')->user_id);
    }

    public function test_one_clinic_never_sees_or_deletes_anothers_invitation(): void
    {
        $other = $this->otherClinic();
        $this->invitations->remember((int) $other->id, 'theirs@example.com', 'hash-2', $this->now());
        $id = (int) DB::table('clinic_invitations')->value('id');

        $this->assertNull($this->invitations->find($this->clinic, $id));
        $this->assertFalse($this->invitations->delete($this->clinic, $id));
        $this->assertSame([], $this->invitations->pending($this->clinic));
        $this->assertCount(1, $this->invitations->pending((int) $other->id));
    }

    public function test_an_accepted_invitation_is_no_longer_waiting(): void
    {
        $this->invitations->remember($this->clinic, 'nurse@example.com', 'hash-1', $this->now());
        $id = (int) DB::table('clinic_invitations')->value('id');
        $nurse = $this->subUser();

        $this->invitations->spend($id, $this->now());
        $this->invitations->accepted($id, (int) $nurse->id, $this->now());

        $this->assertSame([], $this->invitations->pending($this->clinic));
        $this->assertSame((int) $nurse->id, (int) DB::table('clinic_invitations')->value('accepted_user_id'));
    }

    public function test_a_clinic_that_goes_takes_its_invitations_with_it(): void
    {
        $other = $this->otherClinic();
        $this->invitations->remember((int) $other->id, 'theirs@example.com', 'hash-2', $this->now());

        $other->delete();

        $this->assertSame(0, DB::table('clinic_invitations')->count());
    }
}
