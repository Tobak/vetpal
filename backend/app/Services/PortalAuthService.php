<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Http\Middleware\SetLocale;
use App\Mail\PortalPasswordLink;
use App\Mail\PortalSignIn;
use App\Models\PortalUser;
use App\Models\User;
use App\Repositories\PortalLinkRepository;
use App\Repositories\PushSubscriptionRepository;
use App\Support\AppUrl;
use App\Support\OutgoingMail;
use App\Support\SignOut;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Getting into the owners' portal, and the little an owner's account holds.
 *
 * There is no sign-up form, because there is nothing to sign up for: an
 * account is worth having only to whoever a clinic already lists as an owner,
 * with an address. So the whole of it is **one flow** — ask for a link, prove
 * you can read mail at that address, choose a password — and the same flow
 * serves a forgotten password, the account simply being there already.
 *
 * Four rules shape it, and each is one we already keep somewhere:
 *
 *   The answer never says whether the address is known. A page that said so
 *   could be used to find out who is a vet's client, which is the one thing
 *   an address in these records gives away.
 *
 *   Reading a link and spending it are apart (look / setPassword), because
 *   mail scanners follow links by themselves and would otherwise answer for
 *   the person — the reason App\Services\OwnerEmailService and
 *   App\Services\ClinicUserService are both built that way.
 *
 *   The message goes before the hash is kept, so a message the mail server
 *   refused leaves no link behind that was never sent, and the token exists
 *   nowhere but in the message.
 *
 *   A password that is set or reset signs the other devices out. A clinic does
 *   that by deleting the other `sessions` rows; here it is a moment on the row
 *   and a moment in the session (App\Http\Middleware\EnsurePortalSession),
 *   because Laravel fills sessions.user_id from the default guard alone and a
 *   portal session therefore cannot be found in that table at all.
 *
 * Signing in also asks App\Services\PortalAccountService whether any clinic
 * still lists the address: an account nobody lists is deleted at that moment
 * and told why, which is what catches an import, a merge, or a whole practice
 * deleted by cascade, where no listener runs.
 */
class PortalAuthService
{
    /** How long a link is good for. Long enough for mail read at the weekend. */
    public const DAYS = 7;

    /**
     * The page of the portal the link opens, which spends the token itself —
     * below wherever the portal is (App\Support\AppUrl::portal, PORTAL_URL).
     */
    public const PAGE = 'password/';

    /** Where a session keeps the moment it began, so an older one can be turned away. */
    public const SINCE = 'portal_since';

    public function __construct(
        private PortalLinkRepository $accounts,
        private PortalAccountService $portalAccounts,
        private PushSubscriptionRepository $devices,
        private AuthService $clinicAuth,
    ) {}

    /**
     * Ask for a link. A message goes out only if some clinic lists the
     * address — and the answer is the same either way, so this can never be
     * used to find out whose client somebody is.
     *
     * A closed clinic counts here: an address a practice on its way out still
     * holds is the owner's own, and they may want their records while they can.
     */
    public function requestLink(mixed $email): void
    {
        $address = self::address($email);
        if ($address === '' || ! $this->portalAccounts->listed($address)) {
            return;
        }
        try {
            $this->link($address);
        } catch (Throwable $e) {
            // Nobody is told: the answer must not differ by address, and an unknown
            // one has no message that could fail. They can simply ask again.
            report($e);
        }
    }

    /**
     * The owner has just confirmed that the address is theirs
     * (App\Services\OwnerEmailService), so they are offered the portal at the
     * one moment it is certain they can read mail there and that a clinic
     * lists them: the link goes out by itself, and they need never find out
     * the portal exists from anywhere else.
     *
     * **Something always goes out**, but not the same thing twice over:
     *
     *   no account yet   the one-time link that sets a password
     *   an account       App\Mail\PortalSignIn — their address is confirmed
     *                    and here is where to read their animals, with no
     *                    token at all
     *
     * The second exists so that a confirmation is never answered with a
     * password link nobody asked for: to a reader who has an account the
     * first message is the forgotten-password one, and «somebody asked for a
     * new password» is an alarming thing to receive for having confirmed an
     * address.
     *
     * Never throws: the address is confirmed by the time this runs, and a
     * mail server that refused one message is no reason to tell the owner
     * their answer did not count.
     */
    public function offerThePortal(mixed $email): void
    {
        try {
            $address = self::address($email);
            if ($address === '') {
                return;
            }
            if ($this->accounts->byEmail($address) === null) {
                $this->requestLink($address);

                return;
            }
            Mail::to($address)->locale(OutgoingMail::language(null))
                ->send(new PortalSignIn(address: $address, link: AppUrl::portal()));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * What a link is for, so the page it opens can say whose address it is
     * about and whether a password is being chosen or replaced. A read, which
     * changes nothing.
     *
     * @return array{email: string, exists: bool, name: string}
     *
     * @throws RecordException 404 unknown or already spent, 410 too old
     */
    public function look(string $token): array
    {
        $link = $this->pending($token);
        $existing = $this->accounts->byEmail((string) $link->email);

        return ['email' => (string) $link->email, 'exists' => $existing !== null,
            'name' => (string) ($existing->name ?? '')];
    }

    /**
     * The address has proved itself: make the account, or give the one that
     * exists a new password — and sign them in, as a new clinic account and an
     * accepted invitation both are. They have just chosen the password; there
     * is nothing left to ask them for.
     *
     * The link is spent first and in one statement, so of two clicks arriving
     * together exactly one gets through.
     *
     * @return array<string, mixed> the account, as the app may know it
     *
     * @throws RecordException 404 unknown or already spent, 410 too old
     */
    public function setPassword(Request $request, string $token, string $name, string $password): array
    {
        $link = $this->pending($token);
        $address = (string) $link->email;
        $at = now();
        if (! $this->accounts->spend((int) $link->id, $at->format('Y-m-d H:i:s'))) {
            throw new RecordException([__('This link has already been used. Ask for a new one.')], 404);
        }
        $existing = $this->accounts->byEmail($address);
        if ($existing === null) {
            $user = $this->accounts->create($name, $address, $password, self::locale(), $at->format('Y-m-d H:i:s'));
        } else {
            $user = $existing;
            // The name is theirs to correct while they are here; an empty one keeps what it was.
            $this->accounts->update($user, ['password' => $password, 'password_set_at' => $at->format('Y-m-d H:i:s')]
                + ($name === '' ? [] : ['name' => $name]));
            // A reset is a password set by whoever holds the address, which may
            // not be whoever held the devices: they go, exactly as the sessions do.
            $this->forgetDevices($user);
        }
        $this->signIn($request, $user);

        return $this->publicUser($user);
    }

    /**
     * Sign in. The credentials are checked against the portal guard alone, so
     * a clinic's login is no login here and an owner's is none there.
     *
     * @return array<string, mixed>|null null when the credentials are wrong
     *
     * @throws RecordException 403 no clinic lists the address any more (the account goes here)
     */
    public function login(Request $request, string $email, string $password): ?array
    {
        $address = self::address($email);
        if ($address === '' || ! Auth::guard('portal')->attempt(['email' => $address, 'password' => $password])) {
            return null;
        }
        // Lazily, what the listener does eagerly: an account no clinic lists any
        // more has nothing to show, so it goes rather than opening an empty portal.
        if (! $this->portalAccounts->listed($address)) {
            Auth::guard('portal')->logout();
            $this->portalAccounts->forgetIfUnlisted($address);
            throw new RecordException([__('Your clinic no longer has this email address on your record. Ask them to add it again.')], 403);
        }
        $user = $this->current();
        $this->startSession($request);
        // In the login page's language, as a clinic's login (AuthService::keepLocale).
        $locale = SetLocale::asked($request);
        if ($locale !== null && $locale !== $user->locale) {
            $this->accounts->update($user, ['locale' => $locale]);
        }

        return $this->publicUser($user);
    }

    /** Out of the portal, and nothing else: the same browser's clinic login stays (App\Support\SignOut). */
    public function logout(Request $request): void
    {
        self::forgetSession($request);
        SignOut::from($request, 'portal');
    }

    /** The moment a portal session began, gone with its login — the session itself may go on. */
    public static function forgetSession(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SINCE);
        }
    }

    /** Their own name, which is theirs to correct. */
    public function updateDetails(PortalUser $user, string $name): array
    {
        $this->accounts->update($user, ['name' => $name]);

        return $this->publicUser($user);
    }

    /** The language they read the portal in, kept with the account as a clinic's is. */
    public function saveLocale(PortalUser $user, string $locale): array
    {
        $this->accounts->update($user, ['locale' => $locale]);

        return $this->publicUser($user);
    }

    /**
     * A new password: this session goes on, every other one — another browser,
     * another device, somebody who knew the old password — is turned away at
     * its next request (App\Http\Middleware\EnsurePortalSession).
     */
    public function changePassword(Request $request, PortalUser $user, string $password): void
    {
        $at = now();
        $this->accounts->update($user, ['password' => $password, 'password_set_at' => $at->format('Y-m-d H:i:s')]);
        // A new id for this session, and the moment it began moved past the
        // password: every session still carrying the old moment is now stale.
        $this->startSession($request);
        $this->forgetDevices($user);
    }

    /**
     * Every device this account is told on, dropped — what a password set or
     * reset does beside signing the other sessions out, and for the same
     * reason: a password changed because somebody else had the phone must not
     * leave that phone being told when the owner's animals are seen.
     *
     * A device still in their own hands comes back by itself the next time
     * they open the portal, with no prompt and nothing to press
     * (frontend/src/app/core/push.ts `sync`), so the cost of being thorough
     * here is nothing.
     */
    private function forgetDevices(PortalUser $user): void
    {
        $this->devices->forgetAll((int) $user->id);
    }

    /**
     * The owner closes their own portal account. Nothing of a clinic's records
     * is touched — this is only the way in — and they may ask for a link and
     * set a password again whenever they like.
     */
    public function closeAccount(Request $request, PortalUser $user): void
    {
        $this->accounts->delete($user);
        $this->logout($request);
    }

    /**
     * The signed-in owner.
     *
     * @throws RecordException 401 nobody is signed in on the portal guard
     */
    public function current(): PortalUser
    {
        $user = Auth::guard('portal')->user();
        if (! $user instanceof PortalUser) {
            throw new RecordException([__('Please sign in again.')], 401);
        }

        return $user;
    }

    /**
     * What the portal may know about its reader: never the password hash, and
     * nothing of any clinic's — which practices list them comes with their
     * pets, not with their account.
     *
     * `push_key` is the public half of the VAPID pair a browser needs before
     * it can subscribe to notifications, and null when push is not configured
     * at all — which is how the settings page knows to draw no card rather
     * than a switch that could do nothing (App\Services\PortalPushService).
     * It is public by its nature: every subscriber is handed the same one.
     *
     * @return array{id: int, name: string, email: string, locale: ?string, push_key: ?string}
     */
    public function publicUser(PortalUser $user): array
    {
        return ['id' => (int) $user->id, 'name' => (string) $user->name, 'email' => (string) $user->email,
            'locale' => $user->locale === null ? null : (string) $user->locale,
            'push_key' => PortalPushService::publicKey() ?: null];
    }

    /** A fresh session id (session fixation), stamped with the moment it began. */
    private function signIn(Request $request, PortalUser $user): void
    {
        Auth::guard('portal')->login($user);
        $this->startSession($request);
    }

    /**
     * This session began now, so a password set before now does not turn it away.
     *
     * A new id, which the same browser's clinic login has to follow: where the
     * site allows one login per account [285], the clinic's row names the
     * session that signed in last, and an id it no longer names would put the
     * vet out of their clinic for having opened their own pet's portal. Not
     * while an administrator is viewing the account — nothing stamps there.
     */
    private function startSession(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put(self::SINCE, now()->format('Y-m-d H:i:s'));
            $clinic = SignOut::otherSignedIn($request, 'portal') ? Auth::guard('web')->user() : null;
            if ($clinic instanceof User && ! $request->session()->has('impersonator_id')) {
                $this->clinicAuth->markSession($request, $clinic);
            }
        }
    }

    /**
     * Mint a token, write to the address, and only then keep its hash.
     *
     * The message names no clinic: an address may be listed by several
     * practices, and naming them would tell whoever reads the mailbox who the
     * owner's vets are.
     */
    private function link(string $address): void
    {
        $token = bin2hex(random_bytes(32));
        $exists = $this->accounts->byEmail($address) !== null;
        Mail::to($address)->locale(OutgoingMail::language(null))->send(new PortalPasswordLink(
            address: $address,
            link: AppUrl::portal(self::PAGE.$token),
            days: self::DAYS,
            exists: $exists,
        ));
        $this->accounts->remember($address, self::hash($token), now()->format('Y-m-d H:i:s'));
    }

    /**
     * The link behind a token, or the reason it is no good: unknown or spent
     * (one of the two, and we can't tell which — a spent token is gone from
     * the row), or older than we promised it would work for.
     */
    private function pending(string $token): object
    {
        $link = preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $this->accounts->byToken(self::hash($token)) : null;
        if ($link === null) {
            throw new RecordException([__('This link has already been used, or there is no such link. Ask for a new one.')], 404);
        }
        if (self::tooOld($link->token_at)) {
            throw new RecordException([__('This link is older than :days days. Ask for a new one.', ['days' => self::DAYS])], 410);
        }

        return $link;
    }

    /** The language this request is being read in, for a brand-new account. */
    private static function locale(): ?string
    {
        $locale = app()->getLocale();

        return in_array($locale, SetLocale::LOCALES, true) ? $locale : null;
    }

    /**
     * An address as it is stored and compared: trimmed and lowercased, being a
     * login. Empty for anything that is not an address at all — the caller
     * then answers exactly as it would for an address nobody lists, so a
     * malformed one tells the asker nothing either.
     */
    private static function address(mixed $email): string
    {
        $address = PortalAccountService::address($email);

        return $address !== '' && mb_strlen($address) <= 255
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : '';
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
