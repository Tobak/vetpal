<?php

namespace Tests\Feature\Http\Middleware;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** API messages come back in the language the app (or browser) asks for. */
class SetLocaleTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_messages_follow_x_locale(): void
    {
        $this->api()->postJson('/api/records/owners', [], ['X-Locale' => 'el'])->assertStatus(422)
            ->assertJsonFragment(['Το πεδίο «Όνομα» είναι υποχρεωτικό']);
        $this->api()->postJson('/api/records/owners', [], ['X-Locale' => 'en'])->assertStatus(422)
            ->assertJsonFragment(['The field «Name» is required']);
    }

    public function test_spanish_messages(): void
    {
        $this->api()->withHeader('X-Locale', 'es')->getJson('/api/records/owners/O404')->assertNotFound()
            ->assertJsonPath('message', 'No se encontró el registro.');
        $this->api()->withHeader('X-Locale', 'es')->postJson('/api/records/owners', [])->assertStatus(422)
            ->assertJsonFragment(['El campo «Nombre» es obligatorio']);
    }

    public function test_italian_messages(): void
    {
        $this->api()->withHeader('X-Locale', 'it')->getJson('/api/records/owners/O404')->assertNotFound()
            ->assertJsonPath('message', 'Record non trovato.');
        $this->api()->withHeader('X-Locale', 'it')->postJson('/api/records/owners', [])->assertStatus(422)
            ->assertJsonFragment(['Il campo «Nome» è obbligatorio']);
    }

    public function test_messages_follow_the_browser_language(): void
    {
        $this->api()->getJson('/api/records/owners/O404', ['Accept-Language' => 'el-GR,el;q=0.9'])
            ->assertJsonPath('message', 'Η εγγραφή δεν βρέθηκε.');
    }

    public function test_login_messages_too(): void
    {
        $this->postJson('/api/login', ['email' => 'x@example.com', 'password' => 'nope'], ['X-Locale' => 'el', 'Referer' => 'http://localhost/'])
            ->assertStatus(422)->assertJsonPath('message', 'Τα στοιχεία σύνδεσης δεν είναι σωστά.');
    }
}
