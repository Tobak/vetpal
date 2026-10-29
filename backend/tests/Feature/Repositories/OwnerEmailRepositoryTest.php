<?php

namespace Tests\Feature\Repositories;

use App\Repositories\OwnerEmailRepository;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The confirmation state of an owner's address, against the real database:
 * the link remembered and spent, the address only confirmed while it is still
 * the one the link was sent to, and one clinic never reading another's rows —
 * except through a token, which is the one thing that crosses them.
 */
class OwnerEmailRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private OwnerEmailRepository $owners;

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->owners = app(OwnerEmailRepository::class);
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com'])->owner_id;
    }

    /** The row as it starts out: an address, and nothing confirmed about it. */
    public function test_a_new_owner_has_confirmed_nothing(): void
    {
        $row = $this->owners->find($this->owner);
        $this->assertSame('maria@example.com', $row->email);
        $this->assertNull($row->email_confirmed_as);
        $this->assertNull($row->email_confirmed_at);
        $this->assertNull($row->email_token);
    }

    public function test_a_link_is_remembered_and_found_again_by_its_token(): void
    {
        $this->owners->setToken($this->owner, 'the-hash', 'maria@example.com', '2026-10-29 12:00:00');

        $link = $this->owners->byToken('the-hash');
        $this->assertSame($this->owner, $link->owner_id);
        $this->assertSame($this->user->id, (int) $link->user_id);
        $this->assertSame('maria@example.com', $link->email_token_for);
        // The clinic it is from comes with it: the page the link opens says who is asking.
        $this->assertSame($this->user->name, $link->clinic);
        $this->assertSame($this->user->email, $link->clinic_email);

        $this->assertNull($this->owners->byToken('another-hash'));
    }

    /** Confirmed, and the link gone: a second click has nothing left to spend. */
    public function test_confirming_writes_the_address_and_spends_the_link(): void
    {
        $this->owners->setToken($this->owner, 'the-hash', 'maria@example.com', '2026-10-29 12:00:00');

        $this->assertTrue($this->owners->confirm($this->owner, 'maria@example.com', '2026-10-29 12:05:00'));

        $row = $this->owners->find($this->owner);
        $this->assertSame('maria@example.com', $row->email_confirmed_as);
        $this->assertNotNull($row->email_confirmed_at);
        $this->assertNull($row->email_token);
        $this->assertNull($row->email_token_for);
        $this->assertNull($row->email_token_at);
        $this->assertNull($this->owners->byToken('the-hash'));
    }

    /**
     * A link confirms the address it was sent to and no other: the clinic
     * changed the email afterwards, so there is nothing for it to confirm.
     */
    public function test_an_address_changed_since_the_link_went_out_is_not_confirmed_by_it(): void
    {
        $this->owners->setToken($this->owner, 'the-hash', 'maria@example.com', '2026-10-29 12:00:00');
        Tenant::table('owners')->where('owner_id', $this->owner)->update(['email' => 'maria@work.example.com']);

        $this->assertFalse($this->owners->confirm($this->owner, 'maria@example.com', '2026-10-29 12:05:00'));
        $this->assertNull($this->owners->find($this->owner)->email_confirmed_as);
    }

    /**
     * Codes repeat between clinics — the other clinic's first owner is O001
     * too — so a clinic reading or writing a code only ever reaches its own
     * row. Which is exactly why the link carries a token and not a code.
     */
    public function test_the_same_code_in_another_clinic_is_another_row(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, fn () => $this->create('owners',
            ['name' => 'Άλλος Ιδιοκτήτης', 'email' => 'other@example.com'])->owner_id);
        $this->assertSame($this->owner, $theirs); // the same code, a different clinic

        // Read and written here, it is this clinic's owner and nobody else's.
        $this->assertSame('Μαρία Παπαδοπούλου', $this->owners->find($theirs)->name);
        $this->owners->confirm($theirs, 'maria@example.com', '2026-10-29 12:05:00');
        $this->assertNull(Tenant::act($other->id, fn () => $this->owners->find($theirs)->email_confirmed_as));
    }

    /** The token is the one thing that crosses clinics, and it names the one it belongs to. */
    public function test_a_token_finds_its_own_clinic_whichever_one_that_is(): void
    {
        $other = $this->otherClinic();
        Tenant::act($other->id, function () {
            $theirs = $this->create('owners', ['name' => 'Άλλος Ιδιοκτήτης', 'email' => 'other@example.com'])->owner_id;
            $this->owners->setToken($theirs, 'their-hash', 'other@example.com', '2026-10-29 12:00:00');
        });

        // Read from this clinic's request, with no tenant of theirs set anywhere.
        $link = $this->owners->byToken('their-hash');
        $this->assertSame($other->id, (int) $link->user_id);
        $this->assertSame('other@example.com', $link->email_token_for);
        $this->assertSame($other->name, $link->clinic);
    }

    /** The token is the whole of the link, so no two rows can ever hold the same one. */
    public function test_a_token_belongs_to_one_row_only(): void
    {
        $second = $this->create('owners', ['name' => 'Γιώργος', 'email' => 'giorgos@example.com'])->owner_id;
        $this->owners->setToken($this->owner, 'the-hash', 'maria@example.com', '2026-10-29 12:00:00');

        $this->expectExceptionMessageMatches('/Duplicate entry|UNIQUE/i');
        $this->owners->setToken($second, 'the-hash', 'giorgos@example.com', '2026-10-29 12:00:00');
    }
}
