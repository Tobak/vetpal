<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Mail\OwnerMessage;
use App\Services\OwnerMessageService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * A message the clinic writes itself to one owner, over the API:
 * POST /owners/{id}/message.
 */
class OwnerMessageControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app()->setLocale('en');
        config(['mail.locale' => null, 'mail.test_to.address' => null]);
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com'])->owner_id;
        Tenant::table('owners')->where('owner_id', $this->owner)
            ->update(['email_confirmed_as' => 'maria@example.com', 'email_confirmed_at' => now()->format('Y-m-d H:i:s')]);
    }

    /** Not post(): that is the framework's own HTTP helper, and a private one here never loads. */
    private function write(array $body = ['subject' => 'Κλειστά τη Δευτέρα', 'message' => 'Κλειστά τη Δευτέρα.']): TestResponse
    {
        return $this->api()->postJson("/api/owners/{$this->owner}/message", $body);
    }

    public function test_it_sends_the_message_and_says_where_it_went(): void
    {
        $sent = $this->write();

        $sent->assertOk()->assertJsonPath('email', 'maria@example.com')->assertJsonPath('owner', 'Μαρία Παπαδοπούλου');
        $this->assertStringContainsString('maria@example.com', $sent->json('message'));
        Mail::assertSent(OwnerMessage::class, fn (OwnerMessage $mail) => $mail->heading === 'Κλειστά τη Δευτέρα');
    }

    public function test_an_empty_subject_or_message_is_refused(): void
    {
        $this->write(['subject' => '', 'message' => 'Κείμενο'])->assertStatus(422);
        $this->write(['subject' => 'Θέμα', 'message' => ''])->assertStatus(422);
        $this->write([])->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_too_long_is_refused(): void
    {
        $this->write(['subject' => str_repeat('ω', OwnerMessageService::MAX_SUBJECT + 1), 'message' => 'Κείμενο'])
            ->assertStatus(422);
        $this->write(['subject' => 'Θέμα', 'message' => str_repeat('ω', OwnerMessageService::MAX_MESSAGE + 1)])
            ->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_an_unconfirmed_address_is_refused(): void
    {
        Tenant::table('owners')->where('owner_id', $this->owner)->update(['email_confirmed_as' => null]);

        $this->write()->assertStatus(422);
        Mail::assertNothingSent();
    }

    public function test_an_owner_of_another_clinic_is_not_there_to_write_to(): void
    {
        // The code exists — in another clinic — so it is this clinic's answer that counts.
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->create('owners', ['name' => 'Άλλος', 'email' => 'other@example.com']));

        $this->api()->postJson('/api/owners/O999/message', ['subject' => 'Θέμα', 'message' => 'Κείμενο'])
            ->assertNotFound();
        Mail::assertNothingSent();
    }

    public function test_it_needs_a_login(): void
    {
        $this->postJson("/api/owners/{$this->owner}/message", ['subject' => 'Θέμα', 'message' => 'Κείμενο'])
            ->assertUnauthorized();
        Mail::assertNothingSent();
    }

    /**
     * A colleague of the clinic writes to its owners like anyone else: the
     * records are the clinic's, and only the money is the holder's alone.
     */
    public function test_a_colleague_of_the_clinic_may_write_to_its_owners(): void
    {
        $colleague = $this->subUser();

        $this->apiAs($colleague)->postJson("/api/owners/{$this->owner}/message",
            ['subject' => 'Θέμα', 'message' => 'Κείμενο'])->assertOk();
        Mail::assertSent(OwnerMessage::class);
    }
}
