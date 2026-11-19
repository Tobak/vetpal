<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\ClinicInvitation;
use App\Models\User;
use App\Repositories\ClinicInvitationRepository;
use App\Repositories\UserRepository;
use App\Support\AppUrl;
use App\Support\OutgoingMail;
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
    ) {}

    /**
     * Who works here: the owner, the colleagues, and the addresses still
     * being waited on.
     *
     * @return array{people: list<array<string, mixed>>, invitations: list<array<string, mixed>>}
     */
    public function people(User $owner): array
    {
        $people = [['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email,
            'is_owner' => true, 'joined_at' => self::day($owner->created_at)]];
        foreach ($this->users->peopleOf((int) $owner->id) as $person) {
            $people[] = ['id' => $person->id, 'name' => $person->name, 'email' => $person->email,
                'is_owner' => false, 'joined_at' => self::day($person->created_at)];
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
            return $this->link($owner, (string) $invitation->email);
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
     * What a link is for, so the page it opens can say who is asking before
     * anything is made.
     *
     * @return array{clinic: string, email: string}
     *
     * @throws RecordException 404 unknown or already spent, 410 too old, 403 the clinic is closed
     */
    public function look(string $token): array
    {
        $invitation = $this->pending($token);

        return ['clinic' => (string) $invitation->clinic, 'email' => (string) $invitation->email];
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
        $user = DB::transaction(function () use ($invitation, $name, $password) {
            $at = now()->format('Y-m-d H:i:s');
            if (! $this->invitations->spend((int) $invitation->id, $at)) {
                throw RecordException::notFound();
            }
            // A week is long enough for the address to have been taken since it was asked.
            if ($this->users->existsByEmail((string) $invitation->email)) {
                throw new RecordException([__('Someone has taken that email address since the invitation was sent. Ask the clinic for a new one.')], 409);
            }
            $user = $this->users->createForClinic((int) $invitation->user_id, $name, (string) $invitation->email,
                $password, self::locale($invitation->clinic_locale));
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
    private function link(User $owner, string $address): array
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
        $this->invitations->remember((int) $owner->id, $address, self::hash($token), $at);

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
