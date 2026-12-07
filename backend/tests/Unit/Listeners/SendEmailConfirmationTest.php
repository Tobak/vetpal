<?php

namespace Tests\Unit\Listeners;

use App\Events\RecordSaved;
use App\Listeners\SendEmailConfirmation;
use App\Services\OwnerEmailService;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Saving an owner asks whether their address needs the confirmation link —
 * and a row of an import never does, however many owners it brings.
 */
class SendEmailConfirmationTest extends TestCase
{
    /** @var MockInterface&OwnerEmailService */
    private MockInterface $emails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emails = Mockery::mock(OwnerEmailService::class);
    }

    private function handle(string $table, bool $bulk = false, array $before = []): void
    {
        (new SendEmailConfirmation($this->emails))->handle(new RecordSaved($table, 'O001', $before, $bulk));
    }

    public function test_a_saved_owner_is_asked_about(): void
    {
        $this->emails->shouldReceive('afterSave')->once()->with('O001', []);

        $this->handle('owners');
    }

    /** The row as it was goes along: what changed is what decides a portal invitation. */
    public function test_the_row_as_it_was_is_handed_over(): void
    {
        $before = ['owner_id' => 'O001', 'email' => 'maria@example.com', 'portal_invite' => 'no'];
        $this->emails->shouldReceive('afterSave')->once()->with('O001', $before);

        $this->handle('owners', before: $before);
    }

    /** Only the table with an address to confirm: nothing else has one. */
    public function test_a_table_with_no_address_to_confirm_is_passed_over(): void
    {
        $this->emails->shouldNotReceive('afterSave');

        $this->handle('patients');
        $this->handle('appointments');
    }

    /**
     * A file of five hundred owners would otherwise write to five hundred
     * people inside one request; they arrive unconfirmed and the card's own
     * button sends the link.
     */
    public function test_an_imported_row_sends_nothing(): void
    {
        $this->emails->shouldNotReceive('afterSave');

        $this->handle('owners', bulk: true);
    }

    public function test_is_registered_for_the_event(): void
    {
        Event::fake();
        Event::assertListening(RecordSaved::class, SendEmailConfirmation::class);
    }
}
