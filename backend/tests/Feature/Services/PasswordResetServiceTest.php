<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A clinic account's forgotten password against a real database, a colleague's included. */
class PasswordResetServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private PasswordResetService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'http://localhost/backend/public']);
        $this->seedClinic();
        $this->service = app(PasswordResetService::class);
    }

    public function test_an_invited_colleague_resets_their_own_password_and_nobody_elses(): void
    {
        Mail::fake();
        $nurse = $this->subUser();
        $link = null;

        $this->service->requestLink('nurse@example.com');
        Mail::assertSent(PasswordResetLink::class, function (PasswordResetLink $mail) use (&$link) {
            $link = $mail->link;

            return $mail->hasTo('nurse@example.com');
        });
        $token = substr((string) $link, -64);

        $this->assertSame(['email' => 'nurse@example.com'], $this->service->look($token));
        $this->service->reset($token, 'Zymologist7-Nurse');

        $this->assertTrue(Hash::check('Zymologist7-Nurse', (string) User::findOrFail($nurse->id)->password));
        $this->assertTrue(Hash::check('secret-pass', (string) User::findOrFail($this->user->id)->password));

        $this->expectException(RecordException::class);
        $this->service->reset($token, 'Zymologist7-Again');
    }
}
