<?php

namespace App\Listeners;

use App\Services\DeliveryService;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Every email VetPal sends, as it is about to leave [354]: stopped where the
 * administrator has switched email off (or chosen `test` with no test address
 * in `.env`), and otherwise addressed to the one test address while they have
 * chosen `test` — the recipient replaced outright and any copies dropped, as
 * Laravel's own `alwaysTo` did when `.env` alone decided it.
 *
 * Laravel's MessageSending is the one place every message passes, whichever
 * class built it — an owner's notice, a password reset, an invitation — so
 * this is the whole of the switch for email. Returning false is Laravel's own
 * way of calling a message off; the caller sees no error, exactly as when no
 * SMS provider is configured (App\Services\DeliveryService).
 *
 * The address it was really for stays in front of the subject while it goes
 * to the test address (App\Support\OutgoingMail::intendedFor), so a mailbox
 * full of them still says who each was for.
 */
class ApplyDelivery
{
    public function __construct(private DeliveryService $delivery) {}

    public function handle(MessageSending $event): ?bool
    {
        if ($this->delivery->blocked('email')) {
            logger()->info('Email not sent: sending is switched off.', [
                'to' => array_map(fn (Address $a) => $a->getAddress(), $event->message->getTo()),
                'subject' => $event->message->getSubject(),
            ]);

            return false;
        }
        $test = $this->delivery->redirect('email');
        if ($test !== null) {
            $headers = $event->message->getHeaders();
            $headers->remove('Cc');
            $headers->remove('Bcc');
            $event->message->to(new Address($test, (string) config('mail.test_to.name')));
        }

        return null;
    }
}
