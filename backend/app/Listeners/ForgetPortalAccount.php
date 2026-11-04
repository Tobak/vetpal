<?php

namespace App\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Services\PortalAccountService;
use App\Support\Registry;
use Throwable;

/**
 * An owner's portal account goes when the last clinic stops listing their
 * address (App\Services\PortalAccountService).
 *
 * The address on the owner's record is the whole of the link between the two,
 * so changing it is what ends the account — not a field anyone has to
 * remember to clear. It survives while **any** practice still lists the
 * address: an owner who is a client of two clinics and corrects their email
 * at one keeps the other's pets, and only the last change takes the way in
 * with it.
 *
 * It therefore reads the address as it **was** (the event's $before row),
 * which is why App\Services\RecordService hands the stored row over for a
 * table with a 'confirm' field as it does for 'moves_stock' and 'ledger'. A
 * save that didn't touch the address has nothing to do here, and a delete
 * loses the address altogether.
 *
 * It never throws: the record is saved or deleted by the time this runs, and
 * nothing about a portal account is a reason to tell a clinic its work failed.
 * What this misses — an import, a merge, a whole clinic deleted by cascade —
 * is caught when the account next tries to sign in, and swept up by
 * `php artisan vetpal:purge-ended`.
 */
class ForgetPortalAccount
{
    public function __construct(private PortalAccountService $accounts) {}

    public function handleSaved(RecordSaved $event): void
    {
        $field = Registry::confirmField($event->table);
        if ($field === null) {
            return;
        }
        $was = $event->before[$field] ?? null;
        // A new owner, or one saved without touching the address: nothing was lost.
        if (! is_string($was) || $was === '') {
            return;
        }
        $this->forget($was);
    }

    public function handleDeleted(RecordDeleted $event): void
    {
        $field = Registry::confirmField($event->table);
        if ($field === null) {
            return;
        }
        $was = $event->before[$field] ?? null;
        if (is_string($was) && $was !== '') {
            $this->forget($was);
        }
    }

    /** Forget the account for an address no clinic lists any more; never throws. */
    private function forget(string $address): void
    {
        try {
            $this->accounts->forgetIfUnlisted($address);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
