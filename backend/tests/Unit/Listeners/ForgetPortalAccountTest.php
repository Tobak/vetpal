<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Listeners\ForgetPortalAccount;
use App\Services\PortalAccountService;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * An owner's portal account goes when the last clinic stops listing their
 * address. The listener's whole job is to hand over the address as it **was**
 * — the event's stored row — and never to throw: the record is saved or
 * deleted by the time it runs.
 */
class ForgetPortalAccountTest extends TestCase
{
    private MockInterface&PortalAccountService $accounts;

    private ForgetPortalAccount $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = Mockery::mock(PortalAccountService::class);
        $this->listener = new ForgetPortalAccount($this->accounts);
    }

    public function test_a_saved_owner_is_asked_about_the_address_it_had(): void
    {
        $this->accounts->shouldReceive('forgetIfUnlisted')->once()->with('was@example.com');

        $this->listener->handleSaved(new RecordSaved('owners', 'O001', ['email' => 'was@example.com', 'name' => 'Μαρία']));
    }

    public function test_a_new_owner_has_lost_no_address(): void
    {
        $this->accounts->shouldNotReceive('forgetIfUnlisted');

        $this->listener->handleSaved(new RecordSaved('owners', 'O001'));
        $this->listener->handleSaved(new RecordSaved('owners', 'O001', ['email' => null]));
        $this->listener->handleSaved(new RecordSaved('owners', 'O001', ['email' => '']));
    }

    public function test_a_table_with_no_such_field_is_no_business_of_this(): void
    {
        $this->accounts->shouldNotReceive('forgetIfUnlisted');

        $this->listener->handleSaved(new RecordSaved('patients', 'P001', ['email' => 'was@example.com']));
        $this->listener->handleDeleted(new RecordDeleted('patients', 'P001', [], ['email' => 'was@example.com']));
    }

    public function test_a_deleted_owner_takes_their_way_in_with_them(): void
    {
        $this->accounts->shouldReceive('forgetIfUnlisted')->once()->with('maria@example.com');

        $this->listener->handleDeleted(new RecordDeleted('owners', 'O001', [], ['email' => 'maria@example.com']));
    }

    public function test_a_delete_without_the_row_asks_nothing(): void
    {
        $this->accounts->shouldNotReceive('forgetIfUnlisted');

        $this->listener->handleDeleted(new RecordDeleted('owners', 'O001'));
    }

    /** The record is already saved: nothing about a portal account undoes a clinic's work. */
    public function test_it_never_throws(): void
    {
        $this->accounts->shouldReceive('forgetIfUnlisted')->once()->andThrow(new RuntimeException('the database is on fire'));

        $this->listener->handleSaved(new RecordSaved('owners', 'O001', ['email' => 'was@example.com']));

        $this->addToAssertionCount(1); // it got here, which is the whole assertion
    }
}
