<?php

namespace Tests\Unit\Listeners;

use App\Listeners\ApplyDelivery;
use App\Services\DeliveryService;
use Illuminate\Mail\Events\MessageSending;
use Mockery;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Every email as it is about to leave [354]: stopped, readdressed, or let go
 * as it is.
 */
class ApplyDeliveryTest extends TestCase
{
    private function email(): Email
    {
        return (new Email)->subject('Ραντεβού')->to(new Address('maria@example.com'))
            ->cc('reception@example.com')->bcc('archive@example.com')->text('…');
    }

    private function listener(bool $blocked, ?string $redirect): ApplyDelivery
    {
        $delivery = Mockery::mock(DeliveryService::class);
        $delivery->shouldReceive('blocked')->with('email')->andReturn($blocked);
        $delivery->shouldReceive('redirect')->with('email')->andReturn($redirect);

        return new ApplyDelivery($delivery);
    }

    public function test_switched_off_it_is_called_off(): void
    {
        $this->assertFalse($this->listener(true, null)->handle(new MessageSending($this->email())));
    }

    /** To the test address: the recipient replaced outright, the copies dropped. */
    public function test_to_the_test_address_only(): void
    {
        $email = $this->email();

        $this->assertNull($this->listener(false, 'admin@vetpal.net')->handle(new MessageSending($email)));

        $this->assertSame(['admin@vetpal.net'], array_map(fn (Address $a) => $a->getAddress(), $email->getTo()));
        $this->assertSame([], $email->getCc());
        $this->assertSame([], $email->getBcc());
    }

    /** To real addresses: left exactly as it was written. */
    public function test_real_addresses_are_left_alone(): void
    {
        $email = $this->email();

        $this->assertNull($this->listener(false, null)->handle(new MessageSending($email)));

        $this->assertSame(['maria@example.com'], array_map(fn (Address $a) => $a->getAddress(), $email->getTo()));
        $this->assertCount(1, $email->getCc());
    }
}
