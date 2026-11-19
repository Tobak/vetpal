<?php

namespace Tests\Feature\Services;

use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;
use Tests\TestCase;

/**
 * The administrator's switches against a real database and Laravel's own
 * mailer [354]: an email actually handed to the transport — or not — for
 * each choice, whichever class of the app had written it.
 */
class DeliveryServiceTest extends TestCase
{
    use RefreshDatabase;

    /** Send one email as any part of the app would, and answer with who received it (empty: nothing left). */
    private function sendOne(): array
    {
        $this->app->forgetScopedInstances(); // a new request: the switches read afresh
        Mail::raw('Γεια σας', fn ($m) => $m->to('maria@example.com')->cc('reception@example.com')->subject('Ραντεβού'));
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages();
        $last = $messages->last()?->getOriginalMessage();
        $transport->flush();

        return $last === null ? [] : array_map(fn (Address $a) => $a->getAddress(), $last->getTo());
    }

    public function test_each_choice_against_the_real_mailer(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $delivery = app(DeliveryService::class);

        // Nothing chosen, with a test address in .env: as before, to the test address.
        $this->assertSame(['admin@vetpal.net'], $this->sendOne());

        $delivery->set('email', to: 'real');
        $this->assertSame(['maria@example.com'], $this->sendOne());

        app(DeliveryService::class)->set('email', on: false);
        $this->assertSame([], $this->sendOne());

        app(DeliveryService::class)->set('email', on: true, to: 'test');
        $this->assertSame(['admin@vetpal.net'], $this->sendOne());

        // «test» with no test address: nothing at all, never the owner.
        config(['mail.test_to.address' => null]);
        $this->assertSame([], $this->sendOne());
    }

    public function test_the_choices_are_kept(): void
    {
        config(['mail.test_to.address' => null, 'sms.to.number' => '6971234567']);
        app(DeliveryService::class)->set('sms', on: false, to: 'real');
        $this->app->forgetScopedInstances();

        $state = app(DeliveryService::class)->state();
        $this->assertSame(['on' => false, 'to' => 'real', 'chosen' => true, 'test_destination' => '306971234567', 'blocked' => true], $state['sms']);
        $this->assertSame(['on' => true, 'to' => 'real', 'chosen' => false, 'test_destination' => null, 'blocked' => false], $state['email']);
    }
}
