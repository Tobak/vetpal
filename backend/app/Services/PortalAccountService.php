<?php

namespace App\Services;

use App\Models\PortalUser;
use App\Repositories\PortalLinkRepository;
use App\Repositories\PortalRepository;
use App\Support\PortalOwner;

/**
 * Whether a portal account still belongs to anybody, and who it is when it
 * does.
 *
 * The address on the owner's record is the whole of the link between a portal
 * account and a clinic's records, which is what makes this question worth a
 * class of its own: an account exists for as long as **some** clinic lists
 * the address, and the moment the last one changes or deletes it there is
 * nothing left for the account to read, so it goes.
 *
 * It is asked in three places, and they are not the same question:
 *
 *   who()         what the portal shows — the clinics that are open
 *   listed()      whether any clinic at all lists the address, closed ones
 *                 included: a practice switched off for a fortnight must not
 *                 destroy its clients' accounts
 *   forget*()     the deleting itself
 *
 * The deleting has two halves, because either alone leaves a hole. Eagerly,
 * App\Listeners\ForgetPortalAccount hears an owner being saved or deleted and
 * calls forgetIfUnlisted() with the address as it was. Lazily,
 * App\Services\PortalAuthService asks on every sign-in — which catches an
 * import, a merge, and a whole clinic deleted by cascade, where no listener
 * runs at all. `php artisan vetpal:purge-ended` sweeps the rest with
 * forgetOrphans(), so a purged practice leaves no password hash behind for an
 * account that could never sign in again.
 */
class PortalAccountService
{
    public function __construct(private PortalRepository $portal, private PortalLinkRepository $accounts) {}

    /**
     * Who this reader is in the clinics' terms, for everything the portal
     * shows: the (clinic, owner) pairs at the practices that are open.
     */
    public function who(PortalUser $user): PortalOwner
    {
        return PortalOwner::of((string) $user->email,
            $this->portal->ownersByEmail(self::address($user->email)));
    }

    /** Whether any clinic at all lists this address as an owner's — open or closed. */
    public function listed(string $email): bool
    {
        return $this->portal->ownersByEmail(self::address($email), openOnly: false) !== [];
    }

    /**
     * Delete the account for this address if no clinic lists it any more.
     * Returns whether one went. Harmless for an address that never had one.
     */
    public function forgetIfUnlisted(string $email): bool
    {
        $address = self::address($email);
        if ($address === '' || $this->listed($address)) {
            return false;
        }
        $user = $this->accounts->byEmail($address);
        // The links go even without an account: a link out for an address no
        // clinic lists would make one that could read nothing.
        $this->accounts->forgetLinks($address);
        if ($user === null) {
            return false;
        }
        $this->accounts->delete($user);

        return true;
    }

    /** Every account whose address no clinic lists any more; returns how many went. */
    public function forgetOrphans(): int
    {
        return $this->accounts->deleteOrphans();
    }

    /** An address as it is compared and stored: trimmed and lowercased, being a login. */
    public static function address(mixed $email): string
    {
        return mb_strtolower(trim(is_string($email) ? $email : ''));
    }
}
