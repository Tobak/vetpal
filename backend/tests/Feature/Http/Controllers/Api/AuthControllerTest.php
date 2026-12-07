<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Services\SettingService;
use App\Support\ClearCachedFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/login, /api/logout, /api/user over HTTP with Sanctum's session login. */
class AuthControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    /** Requests from the app's own origin are "stateful" (session cookies). */
    private array $stateful = ['Referer' => 'http://localhost/'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_api_requires_login(): void
    {
        $this->getJson('/api/meta')->assertUnauthorized();
        $this->getJson('/api/records/owners')->assertUnauthorized();
        $this->deleteJson('/api/records/owners/O001')->assertUnauthorized();
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_login_user_and_logout(): void
    {
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'wrong'], $this->stateful)->assertStatus(422);
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)
            ->assertOk()->assertJsonPath('user.email', 'vet@example.com')->assertJsonMissingPath('user.password')
            ->assertHeader('Clear-Site-Data', '"cache"'); // nothing of the last person at this browser
        $this->getJson('/api/user', $this->stateful)->assertOk()->assertJsonPath('user.name', $this->user->name);
        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent()->assertHeader('Clear-Site-Data', '"cache"');
    }

    public function test_a_browser_whose_cache_was_cleared_once_signs_in_without_clearing_it_again(): void
    {
        // The flag cookie is sent back as it was set: unencrypted (bootstrap/app.php).
        $this->withUnencryptedCookie(ClearCachedFiles::COOKIE, '1')->withCredentials()
            ->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)
            ->assertOk()->assertHeaderMissing('Clear-Site-Data');
    }

    public function test_login_keeps_the_pages_language_with_the_account(): void
    {
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful + ['X-Locale' => 'es'])
            ->assertOk()->assertJsonPath('user.locale', 'es');
        $this->assertSame('es', $this->user->fresh()->locale);
    }

    public function test_login_validates_input(): void
    {
        $this->postJson('/api/login', ['email' => 'not-an-email'], $this->stateful)->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_sign_up_is_closed_until_an_administrator_opens_it(): void
    {
        Mail::fake();
        $new = ['name' => 'Maria Papadopoulou', 'clinic_name' => ' Paws Clinic ', 'nickname' => 'Maria', 'email' => 'New@Example.com'];
        // Off by default: a 404, as if there were no route.
        $this->postJson('/api/register', $new, $this->stateful)->assertNotFound();
        $this->assertSame(1, User::count());

        app(SettingService::class)->setRegistration(true);

        // The account is made, nobody is signed in, and the address is sent a link.
        $this->postJson('/api/register', $new, $this->stateful + ['X-Locale' => 'es'])->assertStatus(202)
            ->assertJsonPath('message', 'Revise su correo: le hemos enviado un enlace para elegir su contraseña.')
            ->assertJsonMissingPath('user');
        $this->getJson('/api/user', $this->stateful)->assertUnauthorized();
        $account = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame('Maria Papadopoulou', $account->name);
        $this->assertSame('Paws Clinic', $account->clinic_name);
        $this->assertSame('Maria', $account->nickname);
        $this->assertSame('es', $account->locale);
        // Its species and breeds in the page's language, the English name beside them.
        $this->assertSame(['Perro', 'Dog'], array_values((array) DB::table('species')->where('user_id', $account->id)
            ->where('species_id', 'S001')->first(['name', 'name_en'])));
        $this->assertTrue(DB::table('breeds')->where('user_id', $account->id)->where('name', 'Galgo español')->exists());
        $this->assertFalse((bool) $account->quick_start_hidden);
        $link = null;
        Mail::assertSent(PasswordResetLink::class, function (PasswordResetLink $mail) use (&$link) {
            $link = $mail->link;

            return $mail->welcome && $mail->hasTo('new@example.com');
        });
        $this->assertMatchesRegularExpression('~/reset-password/[0-9a-f]{64}\?welcome=1$~', (string) $link);

        // The link sets the first password, which then signs in.
        preg_match('~/reset-password/([0-9a-f]{64})~', (string) $link, $m);
        $this->postJson("/api/password-reset/{$m[1]}", ['password' => 'Brand-new-pass-7', 'password_confirmation' => 'Brand-new-pass-7'],
            $this->stateful)->assertOk();
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'Brand-new-pass-7'], $this->stateful)->assertOk();
    }

    public function test_sign_up_asks_for_the_clinics_name_and_what_to_call_you(): void
    {
        app(SettingService::class)->setRegistration(true);

        $this->postJson('/api/register', ['name' => 'New', 'clinic_name' => '  ', 'email' => 'new@example.com'], $this->stateful)
            ->assertStatus(422)->assertJsonValidationErrors(['clinic_name', 'nickname']);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
    }

    public function test_signing_up_with_an_address_already_an_account_reads_the_same_and_makes_nothing(): void
    {
        Mail::fake();
        app(SettingService::class)->setRegistration(true);

        $this->postJson('/api/register', ['name' => 'Someone', 'clinic_name' => 'Other', 'nickname' => 'S', 'email' => 'vet@example.com'], $this->stateful)->assertStatus(202)
            ->assertJsonPath('message', 'Check your email: a link to choose your password is on its way.');

        $this->assertSame(1, User::count());
        $this->assertNotSame('Someone', $this->user->fresh()->name);
        // Its owner gets an ordinary «new password» link: they may have forgotten.
        Mail::assertSent(PasswordResetLink::class, fn (PasswordResetLink $mail) => ! $mail->welcome && $mail->hasTo('vet@example.com'));
    }

    public function test_a_sign_up_whose_message_does_not_go_leaves_no_account(): void
    {
        app(SettingService::class)->setRegistration(true);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));

        $this->postJson('/api/register', ['name' => 'New', 'clinic_name' => 'Clinic', 'nickname' => 'N', 'email' => 'new@example.com'], $this->stateful)->assertStatus(202);

        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
    }
}
