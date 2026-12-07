<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\OwnerEmailConfirmation;
use App\Repositories\OwnerEmailRepository;
use App\Support\AppUrl;
use App\Support\Notifiable;
use App\Support\OutgoingMail;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * An owner's email address, and whether the owner has said it is theirs.
 *
 * The clinic types an address in; only the owner can say it is right, so
 * until they have followed a one-time link we send them, nothing goes to that
 * address — not a reminder, not an appointment, not a day's sending from the
 * dashboard (App\Support\Notifiable, which the buttons ask as well, so one
 * that would be refused is greyed out rather than offered).
 *
 * What the row keeps is the address that was confirmed, not a yes/no:
 * whether the email in it is confirmed is whether it is still that address.
 * So changing it unconfirms it by itself — through the form, an import,
 * anything that can write a row — and there is no flag for anyone to forget
 * to clear. The pending link is kept the same way: its token only as a hash
 * (the token itself travels in the message and is stored nowhere), with the
 * address it was sent to, so a link confirms that address and no other. Had
 * the clinic changed the email after sending one, the old link confirms
 * nothing.
 *
 * Saving an owner sends a link for an address that hasn't got one
 * (App\Listeners\SendEmailConfirmation) — but an **import** doesn't: it would
 * write to a whole client list at once, in the middle of one HTTP request,
 * and one address of five hundred failing would take the import with it.
 * Imported addresses arrive unconfirmed, and the button on the owner's card
 * sends the link.
 *
 * Nor does an owner whose card says no to messages (owners.notify) get one,
 * by a save or by the button: the confirmation is a message like any other.
 *
 * Confirming is also the moment the owners' portal is offered: the owner has
 * just proved they read mail at an address a clinic lists, which is the whole
 * of what the portal asks of anybody, so the link that sets a password goes
 * out by itself rather than waiting to be discovered
 * (App\Services\PortalAuthService::offerThePortal — nothing to an owner who
 * already has an account, and never a reason for the confirmation to fail).
 * Unless the owner's card says not to invite them (owners.portal_invite):
 * then nothing goes, and the portal is theirs to find and ask a link of.
 *
 * Confirming is not the only moment an address becomes confirmed **and**
 * invitable, so a save offers it too (afterSave): the clinic changes the
 * email to the address the owner already confirmed — nothing to confirm, so
 * no link, and without this no invitation either — or switches «Invite to
 * the owners' portal» back to «Yes» on an owner whose address is confirmed.
 */
class OwnerEmailService
{
    /** How long a link is good for. Long enough for mail read at the weekend. */
    public const DAYS = 7;

    /** The page of the app the link opens, which spends the token itself. */
    public const PAGE = 'confirm-email/';

    public function __construct(private OwnerEmailRepository $owners, private PortalAuthService $portal) {}

    /**
     * Send the owner a link to confirm the address now in their record, as
     * «Send the link again» on their card does: always a fresh token, which
     * is also what stops the one before it working.
     *
     * @return array{email: string, sent_at: string}
     *
     * @throws RecordException 404 no such owner, 422 no address, already confirmed, or the mail was refused
     */
    public function send(string $ownerId): array
    {
        $owner = $this->owners->find($ownerId) ?? throw RecordException::notFound();
        if (! Notifiable::hasEmail($owner->email)) {
            throw new RecordException([__('This owner has no email address, so there is nothing to confirm.')]);
        }
        if (Notifiable::byEmail($owner->email, $owner->email_confirmed_as)) {
            throw new RecordException([__('This address is confirmed already.')]);
        }
        // An owner who wants no messages is not written to for this either.
        if (! Notifiable::wants($owner->notify ?? null)) {
            throw new RecordException([__('This owner does not want emails, so no confirmation link is sent.')]);
        }
        try {
            $sent = $this->link($owner);
            Acted::dispatch('owner_link_sent', 'owners', $ownerId);

            return $sent;
        } catch (Throwable $e) {
            // The clinic asked for this one and is waiting for the answer, so it is told.
            // Nothing was written: the token is only kept once the message has gone.
            report($e);
            throw new RecordException([__('The confirmation message could not be sent. Please try again.')]);
        }
    }

    /**
     * After an owner has been saved: a link for an address that needs one,
     * and nothing at all otherwise — a confirmed address, no address, or one
     * a link is already out for (correcting the owner's phone number is no
     * reason to write to them a second time).
     *
     * Or, for an address that is confirmed, the owners' portal — where this
     * save is what made it worth offering (invitationDue).
     *
     * Never throws. The record is saved by the time this runs, and a mail
     * server that refused the message is no reason to tell the clinic the
     * owner wasn't saved; the card shows the address as unconfirmed and
     * offers the link again.
     *
     * @param  array<string, mixed>  $before  the stored row before an update; empty for a new owner
     */
    public function afterSave(string $ownerId, array $before = []): void
    {
        try {
            $owner = $this->owners->find($ownerId);
            if ($owner === null) {
                return;
            }
            if ($this->needsLink($owner)) {
                $this->link($owner);
            } elseif (self::invitationDue($owner, $before)) {
                // Nothing to an owner who has an account already but the
                // «here is where your animals are» note, and never throws.
                $this->portal->offerThePortal((string) $owner->email);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether this save is what made a confirmed address worth inviting: an
     * update (a new owner is confirmed by nobody yet) leaving the address
     * confirmed, the owner willing to be written to and invited — and either
     * the address changed to that confirmed one, or the invitation was
     * switched on just now. A save that touched neither sends nothing, so an
     * owner is never invited twice for a phone number being corrected.
     *
     * @param  array<string, mixed>  $before
     */
    private static function invitationDue(object $owner, array $before): bool
    {
        if ($before === [] || ! Notifiable::byEmail($owner->email, $owner->email_confirmed_as)
            || ! Notifiable::wants($owner->notify ?? null) || ($owner->portal_invite ?? 'yes') === 'no') {
            return false;
        }
        $was = is_string($before['email'] ?? null) ? $before['email'] : '';
        $changed = mb_strtolower(trim($was)) !== mb_strtolower(trim((string) $owner->email));

        return $changed || ($before['portal_invite'] ?? 'yes') === 'no';
    }

    /**
     * What a link is for, so the page it opens can say whose address it is
     * about and who is asking, before anything is confirmed.
     *
     * @return array{owner: string, clinic: string, email: string, confirmed: bool}
     *
     * @throws RecordException 404 unknown or already spent, 410 too old
     */
    public function look(string $token): array
    {
        return self::answer($this->pending($token), false);
    }

    /**
     * The owner says the address is theirs. The link is spent in the same
     * statement that confirms the address, so it works once and once only,
     * and it confirms the address it was sent to: should the clinic have
     * changed the email since, nothing is confirmed and it says so.
     *
     * @return array{owner: string, clinic: string, email: string, confirmed: bool}
     *
     * @throws RecordException 404 unknown or already spent, 410 too old, 409 the address has changed since
     */
    public function confirm(string $token): array
    {
        $link = $this->pending($token);
        // The write goes through the tenant like every other; the clinic is the one
        // the link itself named, whoever follows it being signed in to nothing.
        $done = Tenant::act((int) $link->user_id, fn () => $this->owners->confirm(
            (string) $link->owner_id, (string) $link->email_token_for, now()->format('Y-m-d H:i:s')));
        if (! $done) {
            throw new RecordException([__('The address has been changed since this link was sent. Ask the clinic for a new one.')], 409);
        }
        // They have just proved they can read mail at an address a clinic lists,
        // which is exactly what the owners' portal asks of anybody: so the way in
        // is offered here rather than left for them to discover. It sends nothing
        // to an owner who already has an account, and never throws — the address
        // is confirmed either way (App\Services\PortalAuthService::offerThePortal).
        // Not where the clinic has said not to invite this owner (owners.portal_invite):
        // they can still ask for a link on the portal's own page.
        if (($link->portal_invite ?? 'yes') !== 'no') {
            $this->portal->offerThePortal((string) $link->email_token_for);
        }

        return self::answer($link, true);
    }

    /**
     * Whether a saved owner is waiting for a link: an address, unconfirmed,
     * no live link out for it — and an owner who wants to be written to at
     * all (owners.notify). Switched back to «Yes», the next save sends it.
     */
    private function needsLink(object $owner): bool
    {
        if (! Notifiable::wants($owner->notify ?? null)
            || ! Notifiable::hasEmail($owner->email) || Notifiable::byEmail($owner->email, $owner->email_confirmed_as)) {
            return false;
        }

        return $owner->email_token === null
            || $owner->email_token_for !== $owner->email
            || self::tooOld($owner->email_token_at);
    }

    /**
     * Mint a token, write to the owner, and only then keep its hash: a
     * message the mail server refused leaves no link behind that was never
     * sent, and the token exists nowhere but in the message.
     *
     * @return array{email: string, sent_at: string}
     */
    private function link(object $owner): array
    {
        $clinic = $this->owners->clinic(Tenant::id());
        $name = (string) ($clinic->name ?? config('app.name'));
        $answerTo = Notifiable::hasEmail(is_string($clinic->email ?? null) ? $clinic->email : null) ? (string) $clinic->email : '';
        $address = (string) $owner->email;
        $token = bin2hex(random_bytes(32));
        Mail::to($address)->locale(OutgoingMail::language($clinic->locale ?? null))->send(new OwnerEmailConfirmation(
            owner: (string) $owner->name,
            clinic: $name,
            address: $address,
            link: AppUrl::page(self::PAGE.$token),
            days: self::DAYS,
            answerTo: $answerTo,
        ));
        $at = now()->format('Y-m-d H:i:s');
        $this->owners->setToken((string) $owner->owner_id, self::hash($token), $address, $at);

        return ['email' => $address, 'sent_at' => mb_substr($at, 0, 16)];
    }

    /**
     * The link behind a token, or the reason it is no good: unknown or spent
     * (one of the two, and we can't tell which — a spent token is gone from
     * the row), or older than we promised it would work for.
     */
    private function pending(string $token): object
    {
        $link = preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $this->owners->byToken(self::hash($token)) : null;
        if ($link === null) {
            throw new RecordException([__('This link has already been used, or there is no such link. Ask the clinic for a new one.')], 404);
        }
        if (self::tooOld($link->email_token_at)) {
            throw new RecordException([__('This link is older than :days days. Ask the clinic for a new one.', ['days' => self::DAYS])], 410);
        }

        return $link;
    }

    /**
     * What the page is told, before and after: whose address, which clinic is
     * asking, and whether it is now confirmed.
     *
     * @return array{owner: string, clinic: string, email: string, confirmed: bool}
     */
    private static function answer(object $link, bool $confirmed): array
    {
        return ['owner' => (string) $link->name, 'clinic' => (string) $link->clinic,
            'email' => (string) $link->email_token_for, 'confirmed' => $confirmed];
    }

    /** Past the days we promised — or with no date at all, which is no promise we can keep. */
    private static function tooOld(mixed $at): bool
    {
        return ! is_string($at) || $at === '' || CarbonImmutable::parse($at)->addDays(self::DAYS)->isPast();
    }

    /** What is kept of a token: the token travels in the message, its hash stays here. */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
