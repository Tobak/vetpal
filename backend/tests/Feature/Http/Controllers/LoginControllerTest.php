<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The login form posted by the browser: it signs in and redirects back into the app. */
class LoginControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        User::factory()->create(['email' => 'vet@example.com', 'password' => Hash::make('secret-pass')]);
    }

    public function test_the_form_signs_in_and_lands_on_the_page_that_asked(): void
    {
        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass', 'base' => '/vetpal/'])
            ->assertRedirect('/vetpal/');
        $this->assertAuthenticated();

        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass',
            'base' => '/vetpal/', 'return' => '/records/patients/P001'])
            ->assertRedirect('/vetpal/records/patients/P001');
    }

    public function test_the_account_takes_the_login_pages_language(): void
    {
        User::where('email', 'vet@example.com')->update(['locale' => 'el']);

        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'not-it', 'base' => '/vetpal/', 'locale' => 'it']);
        $this->assertSame('el', User::firstWhere('email', 'vet@example.com')->locale); // nobody signed in, nothing kept

        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass', 'base' => '/vetpal/', 'locale' => 'it']);
        $taken = User::firstWhere('email', 'vet@example.com')->locale;
        $this->assertSame('it', $taken);

        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass', 'base' => '/vetpal/', 'locale' => 'fr']);
        $kept = User::firstWhere('email', 'vet@example.com')->locale;
        $this->assertSame('it', $kept); // not one of ours: left as it was
    }

    public function test_wrong_credentials_go_back_to_the_login_page_with_the_reason(): void
    {
        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'not-it', 'base' => '/vetpal/'])
            ->assertRedirect('/vetpal/login?failed=1');
        $this->assertGuest();

        // A missing field is the same answer: the page says the credentials didn't match.
        $this->post('/login', ['email' => 'vet@example.com', 'base' => '/vetpal/'])
            ->assertRedirect('/vetpal/login?failed=1');
        // Where they were headed survives the failure.
        $this->post('/login', ['email' => 'x@example.com', 'password' => 'no', 'base' => '/vetpal/', 'return' => '/calendar'])
            ->assertRedirect('/vetpal/login?failed=1&return=%2Fcalendar');
    }

    public function test_a_deactivated_account_is_told_so(): void
    {
        User::where('email', 'vet@example.com')->update(['active' => false]);
        $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass', 'base' => '/vetpal/'])
            ->assertRedirect('/vetpal/login?failed=inactive');
        $this->assertGuest();
    }

    /** The redirect is built from paths of ours only: it can never leave the site. */
    public function test_it_never_redirects_off_the_site(): void
    {
        foreach (['https://evil.example.com/', '//evil.example.com/', '/\\evil.example.com', 'javascript:alert(1)'] as $base) {
            $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass', 'base' => $base])
                ->assertRedirect('/');
        }
        foreach (['https://evil.example.com/', '//evil.example.com/'] as $return) {
            $this->post('/login', ['email' => 'vet@example.com', 'password' => 'secret-pass', 'base' => '/vetpal/', 'return' => $return])
                ->assertRedirect('/vetpal/');
        }
    }

    public function test_the_form_token_is_served_for_the_hidden_field(): void
    {
        $token = $this->getJson('/csrf-token')->assertOk()->json('token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);
    }
}
