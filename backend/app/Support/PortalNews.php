<?php

namespace App\Support;

/**
 * The kinds of news an animal's owner is worth telling on their own device
 * (App\Services\PortalPushService), and the rule about what one may say.
 *
 * Four of them are the four an open portal tab already notices by polling
 * (frontend/src/app/portal/portal-watch.ts); the other three are the ones a
 * tab could never see — an appointment **called off** (a row that has gone is
 * no proof of a cancellation), a **prescription** written, and a request
 * **declined**.
 *
 * What a push may carry is the whole of what is here: the pet's name, the
 * clinic's name, a day and an hour. No diagnosis, no medicine, no reminder's
 * title, no file's name or kind, no clinic's note on a request. A push is
 * decrypted by a service worker with no session behind it and drawn on a lock
 * screen anybody standing nearby can read, so it names the animal and says to
 * come and look — see SKILLS §5.
 */
final class PortalNews
{
    /** An appointment the clinic has just made for one of their animals. */
    public const BOOKED = 'booked';

    /** One they already knew of, now at another hour. */
    public const MOVED = 'moved';

    /** One that is off — cancelled, or deleted outright. */
    public const CALLED_OFF = 'called_off';

    /** A reminder the vet has set: on creation only, never on every save of it. */
    public const REMINDER = 'reminder';

    /** A document shared with them. */
    public const FILE = 'file';

    /** A prescription written for their animal. */
    public const PRESCRIPTION = 'prescription';

    /**
     * An appointment they asked for that the clinic could not take. There is
     * deliberately no `booked` twin of this: the clinic makes the appointment
     * and *then* answers the request, so BOOKED has already said it — with
     * the hour in it, which the answer has not got.
     */
    public const DECLINED = 'declined';

    /**
     * An order from the portal is ready to collect
     * (App\Services\ProductOrderService). An order is the owner's and not
     * an animal's, so it is said with no pet, and with nothing of what was
     * ordered either: a bag of renal diet on a lock screen says what is wrong
     * with the animal.
     */
    public const ORDER_READY = 'order_ready';

    /** An order from the portal the clinic cannot fill. */
    public const ORDER_DECLINED = 'order_declined';

    /** @return list<string> the kinds about an order, which name no animal */
    public static function orderKinds(): array
    {
        return [self::ORDER_READY, self::ORDER_DECLINED];
    }

    /** @return list<string> every kind about an animal, for the tests and for a sanity check */
    public static function kinds(): array
    {
        return [self::BOOKED, self::MOVED, self::CALLED_OFF, self::REMINDER,
            self::FILE, self::PRESCRIPTION, self::DECLINED];
    }
}
