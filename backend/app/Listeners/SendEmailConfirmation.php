<?php

namespace App\Listeners;

use App\Events\RecordSaved;
use App\Services\OwnerEmailService;
use App\Support\Registry;

/**
 * An owner saved with an email address nobody has confirmed is sent the
 * one-time link that confirms it (App\Services\OwnerEmailService).
 *
 * A new address, a changed one, or one typed in long before any of this was
 * asked of it: they all look the same from here, because the row says which
 * address was confirmed rather than carrying a flag — so there is nothing to
 * compare against the row as it was, and an address a live link is already
 * out for is left alone by the service itself.
 *
 * Which tables ask for it is the Registry's business ('confirm' on a field:
 * owners.email). A bulk save says so and is passed over — an import would
 * write to a whole client list inside one request.
 */
class SendEmailConfirmation
{
    public function __construct(private OwnerEmailService $emails) {}

    public function handle(RecordSaved $event): void
    {
        if ($event->bulk || Registry::confirmField($event->table) === null) {
            return;
        }
        $this->emails->afterSave($event->id);
    }
}
