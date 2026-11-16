<?php

namespace Tests\Feature\Console\Commands;

use Base64Url\Base64Url;
use Illuminate\Support\Facades\Artisan;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

/**
 * `php artisan vetpal:push-keys` against the real library: that the pair it
 * makes is a pair the library will actually work with.
 *
 * It is worth a test of its own because the failure it guards against is
 * silent and late — a key pair that looks fine in .env, and then every push
 * refused by every browser, days later, with nobody watching. VetPal makes
 * the pair itself rather than calling `VAPID::createVapidKeys()` (the
 * command says why), so nothing but a test says the two agree about the
 * bytes.
 *
 * Nothing here reaches the network: validating the pair and signing a token
 * with it is all local, and no message is sent.
 */
class PushKeysTest extends TestCase
{
    public function test_the_pair_it_makes_is_one_the_library_accepts(): void
    {
        [$public, $private] = $this->aPair();

        // It refuses anything that is not 65 and 32 bytes once decoded, and
        // hands the raw halves back.
        $vapid = VAPID::validate(['subject' => 'mailto:test@vetpal.net',
            'publicKey' => $public, 'privateKey' => $private]);

        $this->assertSame(Base64Url::decode($public), $vapid['publicKey']);
        $this->assertSame(Base64Url::decode($private), $vapid['privateKey']);
    }

    public function test_the_pair_it_makes_signs_a_real_authorization_header(): void
    {
        [$public, $private] = $this->aPair();

        $headers = VAPID::getVapidHeaders('https://fcm.googleapis.com', 'mailto:test@vetpal.net',
            Base64Url::decode($public), Base64Url::decode($private), ContentEncoding::aes128gcm);

        // The signature is what a browser's push service checks; a pair whose
        // bytes were wrong would not get this far.
        $this->assertStringStartsWith('vapid t=', $headers['Authorization']);
        $this->assertStringContainsString(', k='.$public, $headers['Authorization']);
    }

    public function test_the_two_halves_are_the_lengths_the_standard_says(): void
    {
        [$public, $private] = $this->aPair();

        $point = Base64Url::decode($public);
        // 0x04 and two 32-byte coordinates: the uncompressed P-256 point.
        $this->assertSame(65, strlen($point));
        $this->assertSame("\x04", $point[0]);
        $this->assertSame(32, strlen(Base64Url::decode($private)));
    }

    public function test_each_run_makes_a_different_pair(): void
    {
        [$first] = $this->aPair();
        [$second] = $this->aPair();

        $this->assertNotSame($first, $second);
    }

    /** @return array{string, string} the public and private halves the command printed */
    private function aPair(): array
    {
        Artisan::call('vetpal:push-keys');
        $output = Artisan::output();
        preg_match('/VAPID_PUBLIC_KEY=(\S+)/', $output, $public);
        preg_match('/VAPID_PRIVATE_KEY=(\S+)/', $output, $private);
        $this->assertNotEmpty($public[1] ?? '', "the command printed no key pair:\n$output");

        return [$public[1], $private[1]];
    }
}
