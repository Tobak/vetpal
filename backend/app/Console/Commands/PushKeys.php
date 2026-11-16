<?php

namespace App\Console\Commands;

use Base64Url\Base64Url;
use Illuminate\Console\Command;

/**
 * php artisan vetpal:push-keys — a VAPID key pair for the owners' portal's
 * push notifications (App\Services\PortalPushService).
 *
 * One pair for the whole of VetPal, made once. It is **printed** and never
 * written anywhere: it goes in .env by hand, as every other secret does
 * (SKILLS §5 — secrets are never written to files or docs).
 *
 * Running it again makes a different pair, and swapping the public half out
 * invalidates every subscription a browser has already made against it:
 * owners would silently stop being told until each of them turned the switch
 * off and on again. So it is a first-run command and not a rotation one, and
 * it says so rather than leaving that to be discovered.
 *
 * The pair is made here rather than by the library's own
 * `VAPID::createVapidKeys()`, for one reason: making an elliptic-curve key is
 * the only thing in VetPal that needs openssl.cnf, and the PHP that ships
 * with XAMPP on Windows cannot find it. `openssl_pkey_new` takes the path as
 * an argument, which the library's route does not — and `putenv` is no help,
 * because OpenSSL 3 reads its configuration when the module loads, long
 * before any of our code runs. Everything else is unchanged: the two halves
 * are serialised to exactly the bytes VAPID describes, which the library's
 * own helper confirms when the key is used.
 */
class PushKeys extends Command
{
    protected $signature = 'vetpal:push-keys';

    protected $description = 'Make a VAPID key pair for the portal\'s push notifications (prints it; put it in .env)';

    public function handle(): int
    {
        $keys = self::makePair();
        if ($keys === null) {
            $this->error('Could not make a key pair: OpenSSL would not make an elliptic-curve key.');
            $this->newLine();
            $this->line('That is the one thing here that needs openssl.cnf, and the PHP that ships');
            $this->line('with XAMPP on Windows does not find it by itself. Put the path in .env:');
            $this->line('  OPENSSL_CONF=C:/xampp/php/extras/openssl/openssl.cnf');

            return self::FAILURE;
        }

        if (trim((string) config('webpush.public_key')) !== '') {
            $this->warn('There is already a key pair configured.');
            $this->warn('Replacing it stops every device already subscribed: each owner would have');
            $this->warn('to turn the switch off and on again. Only replace it if you mean to.');
            $this->newLine();
        }

        $this->line('Put these three lines in backend/.env (and nowhere else):');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->line('VAPID_SUBJECT=mailto:'.(config('mail.from.address') ?: 'info@vetpal.net'));
        $this->newLine();
        $this->info('Then: php artisan config:clear');

        return self::SUCCESS;
    }

    /**
     * A P-256 pair in the two shapes VAPID wants: the public half as the
     * uncompressed point 0x04 ‖ x ‖ y (65 bytes) and the private half as the
     * scalar d (32 bytes), both base64url. Null where OpenSSL would not make
     * a key at all.
     *
     * @return array{publicKey: string, privateKey: string}|null
     */
    public static function makePair(): ?array
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $conf = trim((string) config('webpush.openssl_conf'));
        if ($conf !== '' && is_file($conf)) {
            $options['config'] = $conf;
        }
        $key = openssl_pkey_new($options);
        if ($key === false) {
            // Drained, or the next unrelated openssl call reports ours.
            while (openssl_error_string() !== false) {
            }

            return null;
        }
        $ec = openssl_pkey_get_details($key)['ec'] ?? null;
        if (! is_array($ec) || ! isset($ec['x'], $ec['y'], $ec['d'])) {
            return null;
        }

        // Each coordinate is padded to its full 32 bytes: a leading zero byte
        // is part of the number and dropping it makes a key nothing accepts.
        return [
            'publicKey' => Base64Url::encode("\x04".self::pad($ec['x']).self::pad($ec['y'])),
            'privateKey' => Base64Url::encode(self::pad($ec['d'])),
        ];
    }

    /** One 32-byte field element, left-padded. */
    private static function pad(string $value): string
    {
        return str_pad($value, 32, "\0", STR_PAD_LEFT);
    }
}
