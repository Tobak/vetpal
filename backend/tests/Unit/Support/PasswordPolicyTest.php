<?php

namespace Tests\Unit\Support;

use App\Support\PasswordPolicy;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * What a password has to be, wherever one is set. The breached-password check
 * answers "fine" for everything here (Tests\TestCase), so what is left is the
 * length, the shape and the account's own words.
 */
class PasswordPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    /**
     * @return array<int, string>
     */
    private function errors(string $password, ?string $email = null, ?string $name = null, ?string $nickname = null): array
    {
        return Validator::make(['password' => $password], ['password' => PasswordPolicy::rules($email, $name, $nickname)])
            ->errors()->get('password');
    }

    public function test_a_password_of_the_right_shape_passes(): void
    {
        $this->assertSame([], $this->errors('Tetarti-9-Avgoustou'));
        $this->assertSame([], $this->errors('Κωδικός1Μεγάλος')); // Greek letters are letters
    }

    public function test_short_or_one_cased_or_digitless_passwords_are_refused(): void
    {
        $this->assertNotEmpty($this->errors('Short-1a'));
        $this->assertNotEmpty($this->errors('allsmallletters1'));
        $this->assertNotEmpty($this->errors('NoDigitsInHereAtAll'));
    }

    /**
     * bcrypt hashes the first 72 *bytes*, so the cap is counted in bytes: a
     * Greek letter is two of them, and Laravel's own 'max' — which counts
     * characters — would let 40 Greek letters (75 bytes) through as if they
     * were 40, leaving the last three for bcrypt to throw away.
     */
    public function test_the_length_is_capped_in_bytes_because_that_is_what_bcrypt_hashes(): void
    {
        $greek = str_repeat('Κωδικός1', 5);
        $this->assertSame([40, 75], [mb_strlen($greek), strlen($greek)]);
        $this->assertSame(['That password is too long: at most 72 letters, and Greek ones count as two.'], $this->errors($greek));

        // Just inside it, in either alphabet.
        $this->assertSame([], $this->errors(str_repeat('Κωδικός1', 4)));       // 60 bytes
        $this->assertSame([], $this->errors(str_repeat('Kodikos1', 9)));       // 72 bytes exactly
        $this->assertNotEmpty($this->errors(str_repeat('Kodikos1', 9).'A'));   // 73
    }

    public function test_a_password_built_out_of_the_accounts_own_words_is_refused(): void
    {
        $about = 'Choose a password that isn\'t built out of your name, your email or the name of the app.';
        $this->assertSame([$about], $this->errors('Papadopoulou-1821', 'maria@vet-athens.gr', 'Μαρία Papadopoulou'));
        $this->assertSame([$about], $this->errors('Vet-Athens-2026', 'maria@vet-athens.gr', 'Μαρία Papadopoulou'));
        $this->assertSame([$about], $this->errors('VetPal-2026-ok'));
        // A word of the account's that is too short to be a password's own is let be.
        $this->assertSame([], $this->errors('Kalimera-2026', 'leo@example.com', 'Leo'));
        // What to call the reader counts as one of those words [236]: it is on
        // their own dashboard in 32px type, so anybody who has stood behind them
        // has read it — and it needn't be a word of the name beside it, the name
        // there being the practice's as often as a person's.
        $this->assertSame([$about], $this->errors('Despoina-2026', 'info@vet-athens.gr', 'Κλινική Λευκός', 'Despoina'));
        $this->assertSame([], $this->errors('Despoina-2026', 'info@vet-athens.gr', 'Κλινική Λευκός'));
    }
}
