<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\SmsRepository;

/**
 * SMS to the animals' owners: the appointment reminder the day before, a
 * vaccination or deworming due, "the results are in".
 *
 * They are not part of any plan (plans.txt, «Τα SMS ΔΕΝ περιλαμβάνονται στη
 * συνδρομή»): the clinic orders them in PACKAGES, pays only for what it
 * orders, and what it doesn't send never expires. A package is a one-off
 * charge, so it never changes the account's monthly rate.
 *
 * What each side sees is not the same thing, on purpose:
 *   the clinic — how many it has left (settings()), and nothing else
 *   we         — how many it has sent in all, how many it was given, and
 *                every change of that in the account's log
 *                (App\Services\AccountService)
 *
 * The clinic never credits itself here: picking a package makes an order that
 * has to be paid for first (App\Services\OrderService), and the payment is
 * what calls credit(). An administrator's gift goes straight to credit(), as
 * it always did — which is how App\Services\BillingService still tells a
 * package the clinic bought from one we gave it.
 *
 * A message about to go out takes one off the clinic's own through spendOne(),
 * which is what the buttons on the calendar and the dashboard do
 * (App\Services\NotifyService); spend() below is the only place a sent
 * message is ever counted: in the row itself, never past what the account has
 * left. It is counted **before** the message is handed to the provider, so
 * one the clinic cannot pay for is never sent — and giveBack() is the other
 * half of that order, for the message the provider then refuses.
 *
 * Nothing is really charged for a package: no money changes hands anywhere in
 * VetPal. The messages themselves do go out (App\Services\SmsGateway), while
 * there is a provider configured to take them.
 */
class SmsService
{
    /** The packages from plans.txt: how many SMS => what they cost in euro, without VAT. */
    public const PACKAGES = [100 => 8, 500 => 38, 1000 => 72];

    /** The most SMS one account can hold: a guard against a typo, not a policy. */
    public const MAX_CREDITS = 1000000;

    public function __construct(private SmsRepository $sms, private AccountEventRepository $events) {}

    /** How many an account has left to send: what it was given, less what it sent. */
    public static function left(int $credits, int $used): int
    {
        return max(0, $credits - $used);
    }

    /** What a package of $sms costs in euro, or null if we don't sell one that size. */
    public static function price(int $sms): ?int
    {
        return self::PACKAGES[$sms] ?? null;
    }

    /**
     * What $sms cost, in cents: a package at its own price, and any other
     * number at the best price per SMS we sell. Only an administrator can
     * credit an odd number — the app itself sells packages — and what an
     * administrator gives is not billed at all (App\Services\BillingService).
     */
    public static function priceCents(int $sms): int
    {
        if ($sms <= 0) {
            return 0;
        }
        if (isset(self::PACKAGES[$sms])) {
            return self::PACKAGES[$sms] * 100;
        }
        $best = min(array_map(fn (int $n) => self::PACKAGES[$n] / $n, array_keys(self::PACKAGES)));

        return (int) round($sms * $best * 100);
    }

    /**
     * The packages as the app offers them: how many messages, and what they
     * cost (plans.txt's own figures, without VAT).
     *
     * @return array<int, array{sms: int, price_eur: int}>
     */
    public static function packages(): array
    {
        return array_map(fn (int $sms) => ['sms' => $sms, 'price_eur' => self::PACKAGES[$sms]], array_keys(self::PACKAGES));
    }

    /**
     * How many one account has left to send, read off its row.
     *
     * Its own method because two quite different readers ask it: the settings
     * card below, which also wants the packages, and the navbar's counter
     * (App\Http\Controllers\Api\NavCountController), which wants this figure
     * and nothing else and is asked for it on a timer by every open page. One
     * copy of the rule, so neither can drift from the other.
     *
     * Read from the row, not from the model we were handed: the counters are
     * moved in the row itself, so an object loaded a moment earlier may
     * already be behind.
     */
    public function leftFor(User $user): int
    {
        $counts = $this->sms->counts($user->id);

        return self::left((int) $counts->sms_credits, (int) $counts->sms_used);
    }

    /**
     * What the clinic is told: how many SMS it has left, and what a package
     * costs. Never how many it has sent — that is ours to look at.
     *
     * @return array{left: int, packages: array<int, array{sms: int, price_eur: int}>}
     */
    public function settings(User $user): array
    {
        return [
            'left' => $this->leftFor($user),
            'packages' => self::packages(),
        ];
    }

    /**
     * The package the clinic picked, as a size we actually sell — and nothing
     * else: not a number it made up, not a fraction, not a word. It lives here
     * beside PACKAGES so the rule and its wording can't drift from the list
     * they are about; what is done with the answer is
     * App\Services\OrderService's business.
     *
     * @throws RecordException 422 for anything that is not one of our packages
     */
    public static function packageSize(mixed $sms): int
    {
        $size = is_numeric($sms) && (float) $sms === floor((float) $sms) ? (int) $sms : 0;
        if (self::price($size) === null) {
            throw new RecordException([__(':field: one of the packages we sell (:sizes)',
                ['field' => __('SMS'), 'sizes' => implode(', ', array_keys(self::PACKAGES))])]);
        }

        return $size;
    }

    /**
     * Give an account $sms more to send, and write the line an administrator
     * reads for it. A negative $sms takes some back, never below what the
     * account has already sent. The line carries the account's monthly rate as
     * it stands: a package is a one-off charge and doesn't change it.
     *
     * Returns how many the account is left with. $by is who did it — the
     * clinic itself when it orders a package, else the administrator.
     */
    public function credit(User $user, ?User $by, int $sms): int
    {
        $before = $this->sms->counts($user->id);
        $this->sms->credit($user->id, $sms, self::MAX_CREDITS);
        $after = $this->sms->counts($user->id);
        if ((int) $after->sms_credits !== (int) $before->sms_credits) {
            $this->events->add($user->id, $by, 'sms', (string) (int) $before->sms_credits, (string) (int) $after->sms_credits,
                StorageService::monthlyRate((string) $user->plan, (int) $user->paid_blocks));
        }

        return self::left((int) $after->sms_credits, (int) $after->sms_used);
    }

    /**
     * Take one off what the clinic has, for a message that is about to go out,
     * and say how many are left. Nothing is sent here: the caller
     * (App\Services\NotifyService) is what tells the owner, through
     * App\Services\SmsGateway.
     *
     * @throws RecordException 422 when the clinic has none left to send
     */
    public function spendOne(User $user): int
    {
        if (! $this->spend($user->id)) {
            throw new RecordException([__('No SMS left to send. Order a package in your settings.')]);
        }

        $counts = $this->sms->counts($user->id);

        return self::left((int) $counts->sms_credits, (int) $counts->sms_used);
    }

    /**
     * Count $count messages as sent, taking them off what the account has
     * left. The row's own numbers decide, inside one statement, so two
     * messages going out at the same moment can't both take the last one;
     * false means there weren't that many left and nothing was counted.
     *
     * Every message that goes out is counted here and nowhere else (send()).
     */
    public function spend(int $userId, int $count = 1): bool
    {
        return $count >= 1 && $this->sms->spend($userId, $count);
    }

    /**
     * Give $count back, for a message that was counted and then refused by
     * the provider (App\Services\SmsGateway): the clinic pays for messages
     * that went, and one that never left did not go. The order is what makes
     * this the smaller of two wrongs — a message is counted before it is
     * handed over, so that nothing is ever sent that the clinic cannot pay
     * for, and the rare refusal afterwards is put right here.
     *
     * False where there was nothing to give back, which nothing acts on: the
     * message has already failed and the clinic is being told so.
     */
    public function giveBack(int $userId, int $count = 1): bool
    {
        return $count >= 1 && $this->sms->giveBack($userId, $count);
    }
}
