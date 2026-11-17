<?php

namespace App\Support;

use Closure;
use Illuminate\Validation\Rules\Password;

/**
 * What a password has to be, in one place: every point where one is set goes
 * through rules() — changing one's own (App\Http\Controllers\Api\ProfileController),
 * a new account (App\Http\Controllers\Api\AuthController) and an administrator
 * made from the command line (App\Console\Commands\MakeAdmin).
 *
 * The rules, and why these:
 *   at least MIN_LENGTH characters, with upper and lower case and a number —
 *     length does most of the work, so the count is what was raised
 *   at most MAX_BYTES, because bcrypt hashes the first 72 bytes and silently
 *     ignores the rest: a longer password would only pretend to be longer —
 *     counted in bytes, not characters, since a Greek letter is two of them
 *     (36 Greek letters already fill the 72, and without this two passwords
 *     sharing their first 72 bytes would both open the same account)
 *   never one that has turned up in a known breach (Password::uncompromised,
 *     which asks haveibeenpwned.com for the hash's prefix only — the password
 *     itself never leaves the server). If that check can't be reached it
 *     passes, so nobody is locked out of their own account by our outage;
 *     App\Providers\AppServiceProvider keeps its wait short
 *   nothing built out of the account's own name or email, or of VetPal
 *     itself: the first things anyone would try
 *
 * Checked when a password is set, never when one is used: an account whose
 * password no longer measures up still signs in, and is asked to change it
 * the next time it saves one.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 10;

    /** bcrypt only ever hashes the first 72 bytes; anything past that is make-believe. */
    public const MAX_BYTES = 72;

    /** Words of the account's own that a password must not be built from, this long or longer. */
    private const SHORTEST_WORD = 4;

    /**
     * The rules for a new password. $email and $name are the account's own,
     * when they are known, so the password can't be made out of them —
     * $nickname with them, which is what the account is called on its own
     * dashboard and so a word anybody looking over the reader's shoulder has
     * already read.
     *
     * @return array<int, mixed>
     */
    public static function rules(?string $email = null, ?string $name = null, ?string $nickname = null): array
    {
        // Split on whitespace by isAbout(), so the two names are one haystack.
        $name = trim(($name ?? '').' '.($nickname ?? ''));

        return [
            'required', 'string',
            Password::min(self::MIN_LENGTH)->letters()->mixedCase()->numbers()->uncompromised(),
            // Laravel's own 'max' counts characters, so it would let 72 Greek letters
            // through as 144 bytes, of which bcrypt would keep half.
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > self::MAX_BYTES) {
                    $fail(__('That password is too long: at most :max letters, and Greek ones count as two.', ['max' => self::MAX_BYTES]));
                }
            },
            static function (string $attribute, mixed $value, Closure $fail) use ($email, $name): void {
                if (is_string($value) && self::isAbout($value, $email, $name)) {
                    $fail(__('Choose a password that isn\'t built out of your name, your email or the name of the app.'));
                }
            },
        ];
    }

    /** The one line that tells someone what is being asked of them. */
    public static function hint(): string
    {
        return __('At least :min characters, with upper and lower case and a number', ['min' => self::MIN_LENGTH]);
    }

    /**
     * Whether the password is built out of the account's own name or email, or
     * out of VetPal: 'vetpal2026!' and 'Maria-Papadopoulou1' are the first
     * things anyone would try.
     */
    private static function isAbout(string $password, ?string $email, ?string $name): bool
    {
        $words = ['vetpal'];
        // The email's own part and its domain's name ("maria@vet-athens.gr" → maria, vet-athens).
        foreach (preg_split('/[@.]/', mb_strtolower((string) $email)) ?: [] as $part) {
            $words[] = $part;
        }
        foreach (preg_split('/\s+/', mb_strtolower((string) $name)) ?: [] as $part) {
            $words[] = $part;
        }
        $haystack = mb_strtolower($password);
        foreach ($words as $word) {
            $word = trim($word);
            if (mb_strlen($word) >= self::SHORTEST_WORD && str_contains($haystack, $word)) {
                return true;
            }
        }

        return false;
    }
}
