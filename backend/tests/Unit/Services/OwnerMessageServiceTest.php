<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Mail\OwnerMessage;
use App\Repositories\OwnerEmailRepository;
use App\Services\OwnerMessageService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Who may be written to and what may be written: the rules on their own, with
 * the rows mocked.
 */
class OwnerMessageServiceTest extends TestCase
{
    /** @var MockInterface&OwnerEmailRepository */
    private MockInterface $owners;

    private OwnerMessageService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Tenant::set(7);
        app()->setLocale('en');
        config(['mail.locale' => null, 'mail.test_to.address' => null]);
        $this->owners = Mockery::mock(OwnerEmailRepository::class);
        $this->owners->shouldReceive('clinic')->with(7)
            ->andReturn((object) ['name' => 'Κτηνιατρείο Αθηνών', 'email' => 'clinic@example.com', 'locale' => 'el'])->byDefault();
        $this->service = new OwnerMessageService($this->owners);
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An owner with a confirmed address, unless the test says otherwise. */
    private function stored(array $row = []): void
    {
        $this->owners->shouldReceive('find')->with('O001')->andReturn((object) array_merge([
            'owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
            'email_confirmed_as' => 'maria@example.com', 'email_confirmed_at' => '2026-10-01 10:00:00',
            'email_token' => null, 'email_token_for' => null, 'email_token_at' => null,
        ], $row));
    }

    private function send(mixed $subject = 'Κλειστά τη Δευτέρα', mixed $message = 'Κλειστά τη Δευτέρα.'): array
    {
        return $this->service->send('O001', $subject, $message);
    }

    /* ------------------------------------------------------------------ it goes */

    public function test_it_writes_to_the_owner_in_the_clinic_s_name(): void
    {
        Carbon::setTestNow('2026-10-31 12:00:00');
        $this->stored();

        $sent = $this->send();

        $this->assertSame(['owner' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
            'sent_at' => '2026-10-31 12:00'], $sent);
        Mail::assertSent(OwnerMessage::class, function (OwnerMessage $mail) {
            $this->assertSame('Κτηνιατρείο Αθηνών', $mail->clinic);
            $this->assertSame('maria@example.com', $mail->address);
            $this->assertSame('Κλειστά τη Δευτέρα', $mail->heading);

            return true;
        });
    }

    /** The clinic's language, as every message of a clinic's is written in. */
    public function test_it_is_written_in_the_clinic_s_language(): void
    {
        $this->stored();

        $this->send();

        Mail::assertSent(OwnerMessage::class, fn (OwnerMessage $mail) => $mail->locale === 'el');
    }

    /** Nothing is stamped: there is no record this was about, and no tick to set. */
    public function test_nothing_is_marked_as_told(): void
    {
        $this->stored();
        $this->owners->shouldNotReceive('setToken');
        $this->owners->shouldNotReceive('confirm');

        $this->send();
        $this->send(); // and a second message is simply a second message

        $this->assertCount(2, Mail::sent(OwnerMessage::class));
    }

    /* -------------------------------------------------------- who may be written to */

    public function test_an_owner_this_clinic_has_not_got_is_not_found(): void
    {
        $this->owners->shouldReceive('find')->with('O404')->andReturnNull();

        try {
            $this->service->send('O404', 'Θέμα', 'Κείμενο');
            $this->fail('wrote to an owner that is not there');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        Mail::assertNothingSent();
    }

    public function test_an_owner_without_an_address_is_not_written_to(): void
    {
        $this->stored(['email' => null, 'email_confirmed_as' => null]);

        $this->expectExceptionMessage('This owner has no email, so nothing can be sent by email.');
        try {
            $this->send();
        } finally {
            Mail::assertNothingSent();
        }
    }

    /**
     * An address only the clinic has vouched for is not an address to write
     * to — and changing a confirmed one unconfirms it by itself, so a message
     * to the new address waits for the owner too.
     */
    public function test_an_unconfirmed_address_is_not_written_to(): void
    {
        foreach ([null, 'maria@old.example.com'] as $confirmedAs) {
            $owners = Mockery::mock(OwnerEmailRepository::class);
            $owners->shouldReceive('find')->with('O001')->andReturn((object) [
                'owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
                'email_confirmed_as' => $confirmedAs,
            ]);

            try {
                (new OwnerMessageService($owners))->send('O001', 'Θέμα', 'Κείμενο');
                $this->fail('wrote to an unconfirmed address');
            } catch (RecordException $e) {
                $this->assertStringContainsString('not confirmed', $e->errors[0]);
            }
        }
        Mail::assertNothingSent();
    }

    /* ------------------------------------------------------- what may be written */

    public function test_a_message_with_nothing_in_it_is_refused(): void
    {
        $this->stored();

        foreach ([['', 'Κείμενο', 'Write a subject.'], ["  \n ", 'Κείμενο', 'Write a subject.'],
            [null, 'Κείμενο', 'Write a subject.'], ['Θέμα', '', 'Write a message.'],
            ['Θέμα', "\n\t ", 'Write a message.'], ['Θέμα', null, 'Write a message.']] as [$subject, $body, $said]) {
            try {
                $this->send($subject, $body);
                $this->fail('sent '.var_export([$subject, $body], true));
            } catch (RecordException $e) {
                $this->assertSame($said, $e->errors[0]);
            }
        }
        Mail::assertNothingSent();
    }

    public function test_anything_longer_than_we_take_is_refused(): void
    {
        $this->stored();

        try {
            $this->send(str_repeat('ω', OwnerMessageService::MAX_SUBJECT + 1));
            $this->fail('took an over-long subject');
        } catch (RecordException $e) {
            $this->assertStringContainsString((string) OwnerMessageService::MAX_SUBJECT, $e->errors[0]);
        }
        try {
            $this->send(message: str_repeat('ω', OwnerMessageService::MAX_MESSAGE + 1));
            $this->fail('took an over-long message');
        } catch (RecordException $e) {
            $this->assertStringContainsString((string) OwnerMessageService::MAX_MESSAGE, $e->errors[0]);
        }
        Mail::assertNothingSent();
    }

    /**
     * A line break in a mail header is how a header ends, so a subject pasted
     * out of a document is flattened rather than refused.
     */
    public function test_a_subject_is_one_line_of_it(): void
    {
        $this->stored();

        $this->send("Κλειστά\r\nτη Δευτέρα");

        Mail::assertSent(OwnerMessage::class, fn (OwnerMessage $mail) => $mail->heading === 'Κλειστά τη Δευτέρα');
    }

    /** Control characters out, the clinic's own line breaks left in. */
    public function test_control_characters_are_taken_out_and_line_breaks_are_not(): void
    {
        $this->stored();

        $this->send(message: "first\x07 line\nsecond line");

        Mail::assertSent(OwnerMessage::class, fn (OwnerMessage $mail) => $mail->body === "first line\nsecond line");
    }

    /** A message the mail server refused is said so, rather than reported as sent. */
    public function test_a_refused_message_is_not_reported_as_sent(): void
    {
        $this->stored();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $this->expectExceptionMessage('The email could not be sent. Please try again.');
        $this->send();
    }
}
