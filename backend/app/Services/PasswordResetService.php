<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Support\AppUrl;
use App\Support\OutgoingMail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Forgot your password?» on the clinics' login page: ask for a link, prove
 * you read mail at the address the account signs in with, choose a new
 * password. The portal's own (App\Services\PortalAuthService) is built the
 * same way, and so are the rules:
 *
 *   The answer never says whether the address is an account. A page that did
 *   would tell anyone which addresses sign in to VetPal.
 *
 *   Reading a link and spending it are apart (look / reset), because mail
 *   scanners follow links by themselves and would otherwise spend it.
 *
 *   The message goes before the hash is kept, so a message the mail server
 *   refused leaves no link behind, and the token exists nowhere but in it.
 *
 *   A reset signs the account out **everywhere**, remembered browsers
 *   included: whoever asked holds the mailbox, which may not be whoever holds
 *   the devices. Nor does it sign anybody in — the page sends them to the
 *   login form, so their password manager sees the new password used.
 */
class PasswordResetService
{
    /** How long a link is good for: somebody waiting at the login page, not mail read at the weekend. */
    public const MINUTES = 60;

    /** The page of the app the link opens, which spends the token itself. */
    public const PAGE = 'reset-password/';

    public function __construct(private PasswordResetRepository $links, private UserRepository $users) {}

    /**
     * Ask for a link. A message goes out only if an account signs in with the
     * address — and the answer is the same either way.
     */
    public function requestLink(mixed $email): void
    {
        $address = self::address($email);
        $user = $address === '' ? null : $this->links->accountFor($address);
        if ($user === null) {
            return;
        }
        try {
            $this->send($user, false);
        } catch (Throwable $e) {
            // Nobody is told: the answer must not differ by address, and an unknown
            // one has no message that could fail. They can simply ask again.
            report($e);
        }
    }

    /**
     * A clinic that has just signed itself up: the link to choose its first
     * password. Throws when the message does not go, so the sign-up that
     * asked can take the account back rather than leave one nobody can open.
     */
    public function welcome(User $user): void
    {
        $this->send($user, true);
    }

    /** The message, then — only once it has gone — the hash of its token. */
    private function send(User $user, bool $welcome): void
    {
        $token = bin2hex(random_bytes(32));
        // In the language the asking page was in (X-Locale → SetLocale), not the
        // account's: whoever asked is reading that page now, and reads the mail next.
        Mail::to((string) $user->email)->locale(OutgoingMail::language(app()->getLocale()))->send(new PasswordResetLink(
            address: (string) $user->email,
            link: AppUrl::page(self::PAGE.$token.($welcome ? '?welcome=1' : '')),
            minutes: self::MINUTES,
            welcome: $welcome,
        ));
        $this->links->remember((string) $user->email, self::hash($token), now()->format('Y-m-d H:i:s'));
    }

    /**
     * Which address a link is for, so the page can say whose password is being
     * replaced (and a password manager can file it). A read: it spends nothing.
     *
     * @return array{email: string}
     *
     * @throws RecordException 404 unknown or already spent, 410 too old
     */
    public function look(string $token): array
    {
        return ['email' => (string) $this->pending($token)->email];
    }

    /**
     * The address has proved itself: the account gets the new password, and
     * every session it has is ended along with any «remember me».
     *
     * @throws RecordException 404 unknown, already spent, or the account has gone; 410 too old
     */
    public function reset(string $token, string $password): void
    {
        $link = $this->pending($token);
        if (! $this->links->spend(self::hash($token))) {
            throw new RecordException([__('This link has already been used. Ask for a new one.')], 404);
        }
        $user = $this->links->accountFor((string) $link->email);
        if ($user === null) {
            throw new RecordException([__('This link has already been used, or there is no such link. Ask for a new one.')], 404);
        }
        $this->users->resetPassword($user, $password);
        $this->users->endSessionsOf((int) $user->id);
    }

    /**
     * The link behind a token, or the reason it is no good: unknown or spent
     * (one of the two — a spent link's row is gone), or older than promised.
     */
    private function pending(string $token): object
    {
        $link = preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $this->links->byToken(self::hash($token)) : null;
        if ($link === null) {
            throw new RecordException([__('This link has already been used, or there is no such link. Ask for a new one.')], 404);
        }
        if (! is_string($link->created_at) || $link->created_at === ''
            || CarbonImmutable::parse($link->created_at)->addMinutes(self::MINUTES)->isPast()) {
            throw new RecordException([__('This link is older than an hour. Ask for a new one.')], 410);
        }

        return $link;
    }

    /** An address as typed, trimmed; empty for anything that is not an address at all. */
    private static function address(mixed $email): string
    {
        $address = is_string($email) ? trim($email) : '';

        return $address !== '' && mb_strlen($address) <= 255
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : '';
    }

    /** What is kept of a token: the token travels in the message, its hash stays here. */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
