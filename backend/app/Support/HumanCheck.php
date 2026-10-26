<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * A small "are you human?" question for the public contact form: a sum
 * ("7 + 4") and a token holding its answer, encrypted with the app key so
 * the browser can't read it, valid for a while and once only (a used token
 * is remembered until it would have expired). Nothing outside VetPal is
 * involved; it stops simple bots, not a determined person.
 */
final class HumanCheck
{
    private const MINUTES = 30;

    /** @return array{token: string, question: string} */
    public static function make(): array
    {
        [$a, $b] = [random_int(2, 9), random_int(2, 9)];

        return [
            'token' => Crypt::encryptString(json_encode(['answer' => $a + $b, 'until' => time() + self::MINUTES * 60, 'nonce' => bin2hex(random_bytes(8))])),
            'question' => "$a + $b",
        ];
    }

    /** The right answer to a token's question, given in time, and that token not used before. */
    public static function passes(string $token, string $answer): bool
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return false;
        }
        if (! is_array($data) || ($data['until'] ?? 0) < time() || trim($answer) !== (string) ($data['answer'] ?? '')) {
            return false;
        }

        // Once only: the first use claims the token, until it would have expired anyway.
        return Cache::add('human-check:'.hash('sha256', $token), true, self::MINUTES * 60);
    }
}
