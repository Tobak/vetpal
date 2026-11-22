<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ScanRelayRepository;

/**
 * **A phone lent to a desktop as its scanner** [455]. With «one login per
 * account» on, a phone signed in puts the desktop out — and a desktop has no
 * camera that reads codes (Chrome on Windows has no `BarcodeDetector`). So the
 * phone is never signed in: the desktop shows a QR code naming a pairing, the
 * phone opens it and can do exactly one thing with it — hand a string to that
 * one desktop session, which treats it as its own camera's reading.
 *
 * The pairing is the **session's**, not the account's or the clinic's: the
 * desktop's reads ask for the person and the session both, and it ends when
 * that session signs out, when a newer sign-in puts that session out (where
 * the site is set to one login), when the account is switched off, or after
 * `HOURS` — a working day. It reads nothing back to the phone but the
 * practice's name, which the QR code was shown beside anyway.
 *
 * The token is a one-time link's (only its sha256 kept, the route pinning its
 * shape), and the first phone to open it is handed a **device** secret that
 * every scan must carry: a photo of the code taken later is no scanner.
 * Codes are capped in length and in how many may wait, so a lost phone with
 * the page open is a way to fill nothing.
 */
class ScanRelayService
{
    /** How long a pairing lasts: a working day, and the desktop pairs again tomorrow. */
    public const HOURS = 12;

    /** The longest code kept: a pack's 2D code is well under it, a URL on a cage card too. */
    public const MAX_LENGTH = 255;

    /** Codes waiting for a desktop that has stopped asking (a closed laptop): past this the phone is told. */
    public const MAX_WAITING = 50;

    public function __construct(private ScanRelayRepository $pairings, private SettingService $settings) {}

    /**
     * Lend this session a scanner: a new pairing, replacing the session's last.
     *
     * @return array{id: int, token: string, expires_at: string}
     */
    public function open(User $user, string $sessionId): array
    {
        $token = bin2hex(random_bytes(32));
        $expires = now()->addHours(self::HOURS)->format('Y-m-d H:i:s');
        $id = $this->pairings->open((int) $user->id, $sessionId, self::hash($token), $expires, $this->now());

        return ['id' => $id, 'token' => $token, 'expires_at' => $expires];
    }

    /**
     * The desktop's poll: whether a phone has taken the code yet, and the codes
     * it has sent since the last poll, which are handed over once.
     *
     * @return array{phone: bool, codes: list<string>}
     *
     * @throws RecordException 404 where the pairing is not this session's or has run out
     */
    public function poll(User $user, string $sessionId, int $id): array
    {
        $pairing = $this->pairings->mine($id, (int) $user->id, $sessionId, $this->now())
            ?? throw new RecordException([__('The phone is no longer paired. Pair it again.')], 404);

        return ['phone' => $pairing->device !== null, 'codes' => $this->pairings->take($id)];
    }

    public function close(User $user, string $sessionId, int $id): void
    {
        $this->pairings->close($id, (int) $user->id, $sessionId);
    }

    public function closeSession(User $user, string $sessionId): void
    {
        $this->pairings->closeSession((int) $user->id, $sessionId);
    }

    /**
     * What the phone's page says before its camera opens: whose scanner it is
     * about to be, and whether another phone already is.
     *
     * @return array{clinic: string, claimed: bool}
     */
    public function look(string $token): array
    {
        [$pairing, $owner] = $this->live($token);

        return ['clinic' => $owner->clinicRow()->clinicName(), 'claimed' => $pairing->device !== null];
    }

    /**
     * Become the pairing's phone: the secret every scan carries from now on,
     * handed over once and kept only as its hash.
     *
     * @throws RecordException 409 where another phone was first
     */
    public function claim(string $token): string
    {
        [$pairing] = $this->live($token);
        $device = bin2hex(random_bytes(32));
        if (! $this->pairings->claim((int) $pairing->id, self::hash($device))) {
            throw new RecordException([__('Another phone is already the scanner for this computer. Pair again from the computer.')], 409);
        }

        return $device;
    }

    /**
     * A code the phone read, for the desktop's next poll. Control characters
     * go, all but the GS separator a pack's 2D code needs between its fields.
     *
     * @throws RecordException 403 for a device that is not the pairing's, 422 for no code, 429 for a desktop not taking them
     */
    public function push(string $token, mixed $device, mixed $code): void
    {
        [$pairing] = $this->live($token);
        if (! is_string($device) || $pairing->device === null || ! hash_equals((string) $pairing->device, self::hash($device))) {
            throw new RecordException([__('This phone is not the scanner for that computer. Pair again from the computer.')], 403);
        }
        $code = is_string($code) ? trim((string) preg_replace('/[\x00-\x1C\x1E\x1F\x7F]/u', '', $code)) : '';
        if ($code === '') {
            throw new RecordException([__('Nothing was read.')], 422);
        }
        if (mb_strlen($code) > self::MAX_LENGTH) {
            throw new RecordException([__('That code is too long.')], 422);
        }
        if ($this->pairings->waiting((int) $pairing->id) >= self::MAX_WAITING) {
            throw new RecordException([__('The computer is not picking up the scans. Is VetPal still open on it?')], 429);
        }
        $this->pairings->push((int) $pairing->id, $code, $this->now());
    }

    /**
     * The pairing a token names, and its person — only while the session it
     * serves could still be using it.
     *
     * @return array{0: object, 1: User}
     *
     * @throws RecordException 404
     */
    private function live(string $token): array
    {
        $pairing = preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $this->pairings->byToken(self::hash($token), $this->now()) : null;
        $owner = $pairing ? $this->pairings->person((int) $pairing->user_id) : null;
        $gone = ! $pairing || ! $owner || ! $owner->active || ! $owner->clinicRow()->active
            // Put out by a newer sign-in: that desktop will not be polling again.
            || ($this->settings->singleSession() && ! $owner->is_admin && $owner->session_id !== null && $owner->session_id !== $pairing->session_id);
        if ($gone) {
            throw new RecordException([__('This pairing has ended. Show a new code on the computer.')], 404);
        }

        return [$pairing, $owner];
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
