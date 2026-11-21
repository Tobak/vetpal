<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\ClinicInvitation;
use App\Models\User;
use App\Repositories\ClinicInvitationRepository;
use App\Repositories\UserRepository;
use App\Repositories\VetAccountRepository;
use App\Support\AppUrl;
use App\Support\OutgoingMail;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The people who work in a clinic.
 *
 * Until now a clinic was one login. The owner asks an address to join them;
 * a one-time link goes out; whoever opens it chooses a name and a password
 * and becomes a user of that clinic, seeing everything it does. What they
 * don't get is the money — the plan, the space, the SMS packages and the
 * bills stay the owner's (App\Http\Middleware\EnsureClinicOwner), so an
 * invited colleague can't raise the clinic's rate or hand out access to it.
 *
 * Only the owner invites, so a sub-user can never invite another: clinic_id
 * always points at a row that owns itself, and there is no chain to walk.
 *
 * The link is the owner-email-confirmation flow again
 * (App\Services\OwnerEmailService), for the same reasons: only the hash of
 * the token is kept, the message goes before the hash is written so a
 * refused one leaves no link behind, and reading what a link is for is
 * apart from spending it, because mail scanners follow links by themselves
 * and would otherwise answer for the person.
 *
 * An address may be invited only if it is free across the whole of VetPal —
 * it is going to become a sign-in email, which is unique. That is checked
 * when the invitation is sent and again when it is accepted (a week is long
 * enough for someone else to take it), and the unique index is the backstop
 * under both.
 *
 * A login may also **be one of the clinic's vets** [441] (users.veterinarian_id):
 * a vet's card invites the address written on it — the card's and never the
 * request's — and the invitation carries the vet onto the account it makes;
 * someone already signing in to the clinic with that address is linked to the
 * vet straight away instead. One login per vet. All of it — reading the card's
 * state, inviting, taking the invitation back, linking — is the owner's, as
 * everything about who signs in is [442].
 */
class ClinicUserService
{
    /** How long a link is good for. Long enough for mail read at the weekend. */
    public const DAYS = 7;

    /** The page of the app the link opens, which spends the token itself. */
    public const PAGE = 'join/';

    public function __construct(
        private ClinicInvitationRepository $invitations,
        private UserRepository $users,
        private AuthService $auth,
        private ChatService $chat,
        private VetAccountRepository $vets,
    ) {}

    /**
     * Who works here: the owner, the colleagues, and the addresses still
     * being waited on.
     *
     * @return array{people: list<array<string, mixed>>, invitations: list<array<string, mixed>>}
     */
    public function people(User $owner): array
    {
        $colleagues = $this->users->peopleOf((int) $owner->id);
        // Which vet each of them signs in as [441], by the name the card has now;
        // a vet deleted since is no vet at all.
        $ids = array_values(array_unique(array_filter(array_map(fn ($p) => $p->veterinarian_id,
            [$owner, ...$colleagues]), fn ($id) => is_string($id) && $id !== '')));
        $vets = $ids === [] ? [] : $this->vets->names($ids);
        $vet = fn ($p) => $vets[(string) $p->veterinarian_id] ?? null;
        $people = [['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email,
            'is_owner' => true, 'joined_at' => self::day($owner->created_at), 'vet' => $vet($owner)]];
        foreach ($colleagues as $person) {
            $people[] = ['id' => $person->id, 'name' => $person->name, 'email' => $person->email,
                'is_owner' => false, 'joined_at' => self::day($person->created_at), 'vet' => $vet($person)];
        }
        $waiting = [];
        foreach ($this->invitations->pending((int) $owner->id) as $row) {
            $waiting[] = ['id' => $row->id, 'email' => $row->email,
                'sent_at' => self::day($row->token_at), 'expired' => self::tooOld($row->token_at)];
        }

        return ['people' => $people, 'invitations' => $waiting];
    }

    /**
     * Ask an address to join the clinic. Always a fresh token, which is also
     * what stops the one before it.
     *
     * @return array{email: string, sent_at: string}
     *
     * @throws RecordException 422 the address is taken, is the owner's own, or the message was refused
     */
    public function invite(User $owner, mixed $email): array
    {
        $address = self::address($email);
        if (strcasecmp($address, (string) $owner->email) === 0) {
            throw new RecordException([__('That is your own address — you are already in this clinic.')]);
        }
        if ($this->users->existsByEmail($address)) {
            throw new RecordException([__('Someone already uses that email address. Ask them for another one.')]);
        }
        try {
            $sent = $this->link($owner, $address);
            Acted::dispatch('colleague_invited', name: $address);

            return $sent;
        } catch (Throwable $e) {
            // The owner asked for this one and is waiting for the answer, so they are told.
            // Nothing was written: the token is only kept once the message has gone.
            report($e);
            throw new RecordException([__('The invitation could not be sent. Please try again.')]);
        }
    }

    /**
     * Send the link again, to the address the invitation is for — a fresh
     * token every time, which also stops the one before it.
     *
     * @return array{email: string, sent_at: string}
     *
     * @throws RecordException 404 no such invitation, 422 already answered, taken since, or the message was refused
     */
    public function resend(User $owner, int $id): array
    {
        $invitation = $this->invitations->find((int) $owner->id, $id) ?? throw RecordException::notFound();
        if ($invitation->accepted_at !== null) {
            throw new RecordException([__('That invitation has been accepted already.')]);
        }
        if ($this->users->existsByEmail((string) $invitation->email)) {
            throw new RecordException([__('Someone already uses that email address. Ask them for another one.')]);
        }
        try {
            return $this->link($owner, (string) $invitation->email, self::vetOf($invitation));
        } catch (Throwable $e) {
            report($e);
            throw new RecordException([__('The invitation could not be sent. Please try again.')]);
        }
    }

    /** Take back an invitation nobody has answered; its link stops working with it. */
    public function cancel(User $owner, int $id): void
    {
        if (! $this->invitations->delete((int) $owner->id, $id)) {
            throw RecordException::notFound();
        }
    }

    /**
     * Remove a colleague from the clinic: their login goes and they are
     * signed out at once, wherever they were.
     *
     * Nothing of the clinic's goes with them — every record belongs to the
     * owner, and attachments.uploaded_by is cleared rather than cascaded, so
     * what they uploaded stays where it is.
     *
     * @throws RecordException 404 not one of this clinic's people
     */
    public function remove(User $owner, int $id): string
    {
        $person = $this->users->personOf((int) $owner->id, $id) ?? throw RecordException::notFound();
        $name = (string) $person->name;
        DB::transaction(function () use ($owner, $person) {
            $this->users->endSessionsOf((int) $person->id);
            $this->invitations->forget((int) $owner->id, (string) $person->email);
            $person->delete();
        });
        Acted::dispatch('colleague_removed', name: $name);

        return $name;
    }

    /**
     * What a vet's card says about signing in [441], for the account holder [442]:
     *   linked    someone signs in as this vet (name, email, is_owner)
     *   no_email  the card has no address to invite
     *   member    the address is already one of the clinic's logins, not yet this vet's
     *   taken     the address signs in to VetPal somewhere else
     *   invited   an invitation is waiting (sent_at); expired once it has run out
     *   none      nothing yet: the owner may invite
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 not one of this clinic's vets
     */
    public function vetAccount(int $clinicId, string $vetId): array
    {
        $vet = $this->vets->vet($vetId) ?? throw RecordException::notFound();
        $linked = $this->users->byVet($clinicId, $vetId);
        if ($linked !== null) {
            return ['state' => 'linked', 'name' => (string) $linked->name, 'email' => (string) $linked->email,
                'is_owner' => $linked->clinic_id === null];
        }
        $address = self::vetAddress($vet);
        if ($address === '') {
            return ['state' => 'no_email'];
        }
        $member = $this->users->memberByEmail($clinicId, $address);
        if ($member !== null) {
            return ['state' => 'member', 'name' => (string) $member->name, 'email' => $address,
                'is_owner' => $member->clinic_id === null];
        }
        if ($this->users->existsByEmail($address)) {
            return ['state' => 'taken', 'email' => $address];
        }
        $waiting = $this->invitations->pendingFor($clinicId, $address);
        if ($waiting !== null && $waiting->token_at !== null) {
            return ['state' => self::tooOld($waiting->token_at) ? 'expired' : 'invited', 'email' => $address,
                'sent_at' => self::day($waiting->token_at)];
        }

        return ['state' => 'none', 'email' => $address];
    }

    /**
     * What a colleague is told of a vet's signing in [443][446], and nothing
     * more: `account` — an active login in the clinic, linked to the vet or
     * signing in with the address on the vet's card (not whether they are
     * signed in now); else `invited` — an invitation to the card's address is
     * waiting and has not run out; else `none`. Never who, which address, or
     * when.
     *
     * @return 'account'|'invited'|'none'
     *
     * @throws RecordException 404 not one of this clinic's vets
     */
    public function vetStanding(int $clinicId, string $vetId): string
    {
        $vet = $this->vets->vet($vetId) ?? throw RecordException::notFound();
        $address = self::vetAddress($vet);
        $person = $this->users->byVet($clinicId, $vetId)
            ?? ($address === '' ? null : $this->users->memberByEmail($clinicId, $address));
        if ($person !== null && (bool) $person->active) {
            return 'account';
        }
        $waiting = $address === '' ? null : $this->invitations->pendingFor($clinicId, $address);

        return $waiting !== null && ! self::tooOld($waiting->token_at) ? 'invited' : 'none';
    }

    /**
     * What of a vet's card may not change now [454] (the Registry's `locker`,
     * asked by RecordService::normalize on every update and by show for the
     * card): the address, while an invitation is waiting on it — the
     * invitation is found by the card's address, so a new one would leave it
     * where no button on the card could take it back — and while a colleague
     * signs in as the vet. It opens again when the invitation is taken back
     * or the colleague removed. The account holder's own link locks nothing:
     * nobody can remove them, so it would never open again.
     *
     * @return array<string, string> field => why, in the reader's language
     */
    public function lockedFields(string $vetId): array
    {
        $vet = $this->vets->vet($vetId);
        if ($vet === null) {
            return [];
        }
        $clinicId = Tenant::id();
        $linked = $this->users->byVet($clinicId, $vetId);
        if ($linked !== null && $linked->clinic_id !== null) {
            return ['email' => __('A colleague signs in to the clinic as this vet, so the address can’t be changed until they are removed.')];
        }
        $address = self::vetAddress($vet);
        if ($address !== '' && $this->invitations->pendingFor($clinicId, $address) !== null) {
            return ['email' => __('An invitation to sign in was sent to this address, so it can’t be changed until the invitation is cancelled.')];
        }

        return [];
    }

    /**
     * Ask a vet to sign in, at the address on **their card** — never one a
     * request carries: the card is what the clinic wrote down about them.
     *
     * @return array{email: string, sent_at: string}
     *
     * @throws RecordException 404 not one of this clinic's vets, 422 no address, already signing in, taken, or refused
     */
    public function inviteVet(User $owner, string $vetId): array
    {
        $vet = $this->vets->vet($vetId) ?? throw RecordException::notFound();
        if ($this->users->byVet((int) $owner->id, $vetId) !== null) {
            throw new RecordException([__('This vet already signs in to the clinic.')]);
        }
        $address = self::vetAddress($vet);
        if ($address === '') {
            throw new RecordException([__('Write the vet’s email address on their card first.')]);
        }
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false || mb_strlen($address) > 255) {
            throw new RecordException([__('That is not an email address.')]);
        }
        if ($this->users->memberByEmail((int) $owner->id, $address) !== null) {
            throw new RecordException([__('Someone in this clinic already signs in with that address. Link them to the vet instead.')]);
        }
        if ($this->users->existsByEmail($address)) {
            throw new RecordException([__('Someone already uses that email address. Ask them for another one.')]);
        }
        try {
            $sent = $this->link($owner, $address, $vetId);
        } catch (Throwable $e) {
            report($e);
            throw new RecordException([__('The invitation could not be sent. Please try again.')]);
        }
        Acted::dispatch('colleague_invited', name: (string) $vet->name);

        return $sent;
    }

    /**
     * The vet's address is already one of the clinic's logins: that person
     * signs in as the vet from now on, and nobody else does.
     *
     * @return string who signs in as the vet now
     *
     * @throws RecordException 404 not one of this clinic's vets, 422 nobody here signs in with the card's address
     */
    public function linkVet(User $owner, string $vetId): string
    {
        $vet = $this->vets->vet($vetId) ?? throw RecordException::notFound();
        $address = self::vetAddress($vet);
        $member = $address === '' ? null : $this->users->memberByEmail((int) $owner->id, $address);
        if ($member === null) {
            throw new RecordException([__('Nobody in this clinic signs in with the address on the vet’s card.')]);
        }
        $this->users->setVet((int) $owner->id, (int) $member->id, $vetId);

        return (string) $member->name;
    }

    /**
     * Take back the invitation waiting on the vet's address [442]: its link
     * stops working with it, as from the People card.
     *
     * @throws RecordException 404 not one of this clinic's vets, or nothing is waiting on their address
     */
    public function cancelVet(User $owner, string $vetId): void
    {
        $vet = $this->vets->vet($vetId) ?? throw RecordException::notFound();
        $address = self::vetAddress($vet);
        $waiting = $address === '' ? null : $this->invitations->pendingFor((int) $owner->id, $address);
        if ($waiting === null) {
            throw RecordException::notFound();
        }
        $this->cancel($owner, (int) $waiting->id);
    }

    /**
     * What a link is for, so the page it opens can say who is asking before
     * anything is made.
     *
     * @return array{clinic: string, email: string, name: string} name: the vet the card invited, or ''
     *
     * @throws RecordException 404 unknown or already spent, 410 too old, 403 the clinic is closed
     */
    public function look(string $token): array
    {
        $invitation = $this->pending($token);
        $vet = $this->invitedVet($invitation);

        return ['clinic' => (string) $invitation->clinic, 'email' => (string) $invitation->email,
            'name' => $vet === null ? '' : (string) $vet->name];
    }

    /**
     * Someone answers the invitation: the link is spent and the account is
     * made, in one transaction, so a second click makes nobody twice.
     *
     * The spend is the lock. It is a single UPDATE that only touches a row
     * whose token is still there, so of two requests arriving together
     * exactly one changes a row and the other is told the link is gone —
     * without it, both would go on to create a user.
     *
     * @throws RecordException 404 unknown or already spent, 410 too old, 403 the clinic is closed, 409 the address was taken meanwhile
     */
    public function accept(Request $request, string $token, string $name, string $password): array
    {
        $invitation = $this->pending($token);
        // The vet the card invited, if the card is still there [441].
        $vetId = $this->invitedVet($invitation)?->veterinarian_id;
        $user = DB::transaction(function () use ($invitation, $name, $password, $vetId) {
            $at = now()->format('Y-m-d H:i:s');
            if (! $this->invitations->spend((int) $invitation->id, $at)) {
                throw RecordException::notFound();
            }
            // A week is long enough for the address to have been taken since it was asked.
            if ($this->users->existsByEmail((string) $invitation->email)) {
                throw new RecordException([__('Someone has taken that email address since the invitation was sent. Ask the clinic for a new one.')], 409);
            }
            if ($vetId !== null) {
                $this->users->clearVet((int) $invitation->user_id, (string) $vetId); // one login per vet
            }
            $user = $this->users->createForClinic((int) $invitation->user_id, $name, (string) $invitation->email,
                $password, self::locale($invitation->clinic_locale), $vetId === null ? null : (string) $vetId);
            // Their reading of the clinic's conversation starts here [327]: what
            // was said before they joined was not theirs to read, so it is not
            // theirs to be behind on either (App\Services\ChatService).
            $this->chat->startWhereItIs($user, (int) $invitation->user_id);
            $this->invitations->accepted((int) $invitation->id, (int) $user->id, $at);

            return $user;
        });
        // Signed in straight away, as a new account is (App\Services\AuthService::register):
        // they have just chosen the password, and there is nothing to ask them for again.
        // Only where there is a session to sign them into — the app's own requests carry
        // one, but the account is made either way and they can simply sign in.
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
            $this->auth->markSession($request, $user); // the session «one login per account» lets through [285]
        }

        return $this->auth->publicUser($user);
    }

    /**
     * Mint a token, write to the address, and only then keep its hash: a
     * message the mail server refused leaves no link behind that was never
     * sent, and the token exists nowhere but in the message.
     *
     * @return array{email: string, sent_at: string}
     */
    private function link(User $owner, string $address, ?string $vetId = null): array
    {
        // The practice by the name it calls itself [330], the account's where
        // it has not said (App\Models\User::clinicName): whoever is being
        // asked in is being asked into a clinic.
        $clinic = $owner->clinicName() !== '' ? $owner->clinicName() : (string) config('app.name');
        $token = bin2hex(random_bytes(32));
        Mail::to($address)->locale(OutgoingMail::language($owner->locale))->send(new ClinicInvitation(
            clinic: $clinic,
            address: $address,
            link: AppUrl::page(self::PAGE.$token),
            days: self::DAYS,
            answerTo: (string) $owner->email,
        ));
        $at = now()->format('Y-m-d H:i:s');
        $this->invitations->remember((int) $owner->id, $address, self::hash($token), $at, $vetId);

        return ['email' => $address, 'sent_at' => mb_substr($at, 0, 16)];
    }

    /**
     * The invitation behind a token, or the reason it is no good: unknown or
     * spent (one of the two, and we can't tell which — a spent token is gone
     * from the row), older than we promised it would work for, or for a
     * clinic that has since been closed.
     */
    private function pending(string $token): object
    {
        $invitation = preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $this->invitations->byToken(self::hash($token)) : null;
        if ($invitation === null) {
            throw new RecordException([__('This invitation has already been used, or there is no such invitation. Ask the clinic for a new one.')], 404);
        }
        if (self::tooOld($invitation->token_at)) {
            throw new RecordException([__('This invitation is older than :days days. Ask the clinic for a new one.', ['days' => self::DAYS])], 410);
        }
        if (! $invitation->clinic_active) {
            throw new RecordException([__('This clinic is not open at the moment. Ask them to get in touch with us.')], 403);
        }

        return $invitation;
    }

    /**
     * The vet an invitation was sent from the card of, read in the inviting
     * clinic (whoever follows the link is signed in to nothing) — or null
     * where it was sent from no card, or the card has gone since.
     */
    private function invitedVet(object $invitation): ?object
    {
        $id = self::vetOf($invitation);

        return $id === null ? null : Tenant::act((int) $invitation->user_id, fn () => $this->vets->vet($id));
    }

    /** The vet an invitation row names, if any. */
    private static function vetOf(object $invitation): ?string
    {
        $id = $invitation->veterinarian_id ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** A vet card's address, as a login would hold it. */
    private static function vetAddress(object $vet): string
    {
        return mb_strtolower(trim(is_string($vet->email ?? null) ? $vet->email : ''));
    }

    /** An address as it will be stored: trimmed and lowercased, since it is a login. */
    private static function address(mixed $email): string
    {
        $address = mb_strtolower(trim(is_string($email) ? $email : ''));
        if ($address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false || mb_strlen($address) > 255) {
            throw new RecordException([__('That is not an email address.')]);
        }

        return $address;
    }

    /** The clinic's language, for the account that is about to read the app in it. */
    private static function locale(mixed $locale): ?string
    {
        return is_string($locale) && $locale !== '' ? $locale : null;
    }

    /** Past the days we promised — or with no date at all, which is no promise we can keep. */
    private static function tooOld(mixed $at): bool
    {
        return ! is_string($at) || $at === '' || CarbonImmutable::parse($at)->addDays(self::DAYS)->isPast();
    }

    /** A date as the app shows it, to the minute. */
    private static function day(mixed $at): string
    {
        if ($at === null || $at === '') {
            return '';
        }

        return CarbonImmutable::parse(is_string($at) ? $at : (string) $at)->format('Y-m-d H:i');
    }

    /** What is kept of a token: the token travels in the message, its hash stays here. */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
