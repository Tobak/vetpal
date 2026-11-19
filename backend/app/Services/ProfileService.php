<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\UserRepository;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * A signed-in user's own settings: name, what to call them, password, language, how much room
 * its files may take, and the SMS it has left to send. Reading those two is
 * a setting; buying either is a payment, and that is
 * App\Services\OrderService — addSpace() and changePlan() below are what its
 * payment calls (the plan being the third thing it sells, and the only one
 * that also starts a charging period). Not its email: that is what the account signs in
 * with, set when it is created and changed by us in the database, never
 * through the app (App\Repositories\UserRepository::update drops it).
 * (Checking the current password is done by the request's validation,
 * App\Http\Controllers\Api\ProfileController.)
 */
class ProfileService
{
    public function __construct(private UserRepository $users, private AuthService $auth, private StorageService $storage,
        private AccountEventRepository $events, private SmsService $sms, private BillingService $billing) {}

    /**
     * The account's name, and what to call whoever is reading it. The second
     * is the signed-in row's own and the normal state of it is empty: left
     * blank it is stored as nothing, and the greeting falls back to the name
     * (App\Services\AuthService::publicUser is what both are read from).
     */
    public function updateDetails(User $user, string $name, ?string $nickname = null): array
    {
        $this->users->update($user, ['name' => $name, 'nickname' => ($nickname ?? '') === '' ? null : $nickname]);

        return $this->auth->publicUser($user);
    }

    /**
     * The practice's letterhead: **what it is called** [330], where it is, how
     * it is reached and its ΑΦΜ — what a printed prescription has to carry
     * (Reg. (EU) 2019/6 art. 105(5)(d)) and what any document the app prints
     * later will head itself with. An empty box is stored as nothing, so a
     * line the practice does not have is left off the sheet rather than
     * printed blank — and an empty name is the account's own
     * (App\Models\User::clinicName), the one of the five with somewhere to
     * fall back to.
     *
     * Written on the **clinic's** row and not the signed-in one, like the plan
     * and the people: a colleague invited into a clinic prints the clinic's
     * letterhead. The route is the owner's (App\Http\Middleware\EnsureClinicOwner),
     * so $user is already that row.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, mixed>
     */
    public function updatePractice(User $user, array $values): array
    {
        $this->users->update($user, array_map(fn (?string $v) => ($v ?? '') === '' ? null : $v, $values));

        return $this->auth->publicUser($user);
    }

    /**
     * A new password: this session goes on (with a new ID), every other one —
     * other browsers, other devices, someone who knew the old password — ends.
     *
     * The new id is stamped on the row as well [285], or «one login per
     * account» would put this very reader out at their next request: the id it
     * compares against would still be the one this regenerate just replaced.
     */
    public function changePassword(Request $request, User $user, string $password): void
    {
        $this->users->update($user, ['password' => $password]);
        $request->session()->regenerate();
        $this->users->endOtherSessions($user->id, $request->session()->getId());
        $this->auth->markSession($request, $user);
    }

    public function setLocale(User $user, string $locale): array
    {
        $this->users->update($user, ['locale' => $locale]);

        return $this->auth->publicUser($user);
    }

    /**
     * What the clinic's charging periods come to: the one that is running, as
     * it is heading, and the ones before it — its plan whole, its space by whole
     * months of it, plus the SMS it ordered (App\Services\BillingService).
     */
    public function bills(User $user): array
    {
        return $this->billing->periods($user);
    }

    /**
     * And what the month after the one that is running will come to, if
     * nothing changes — null where there is no next month to charge
     * (App\Services\BillingService::next).
     *
     * @return array<string, mixed>|null
     */
    public function nextBill(User $user): ?array
    {
        return $this->billing->next($user);
    }

    /**
     * How many SMS the clinic has left to send, and what a package costs. How
     * many it has sent is not in there: it is told what it has, not what it
     * has done (App\Services\SmsService).
     */
    public function sms(User $user): array
    {
        return $this->sms->settings($user);
    }

    /** How full the clinic is and the room it can add itself. */
    public function storage(User $user): array
    {
        return $this->storage->settings($user);
    }

    /**
     * Add the space a clinic has paid for, in GB — at least what its plan
     * comes with. This is the one place that changes what it is charged for:
     * the blocks above its plan are recorded with the allowance.
     *
     * Only a paid order calls it (App\Services\OrderService::pay): picking
     * space on the settings page adds nothing, exactly as picking a package
     * of SMS adds nothing. The event it writes is the clinic's own purchase,
     * which is what the account's log and its bills are read from.
     *
     * @throws RecordException 422 if it is outside what the clinic may set
     */
    public function addSpace(User $user, mixed $gb): array
    {
        $plan = (string) $user->plan;
        $blocks = max(0, (int) $user->paid_blocks);
        $bytes = $this->storage->selfServeBytes($gb, $plan, $blocks);
        // Never below the room it already has: an administrator may have given it
        // more than it bought, and buying more must not take that away. Nor below
        // what it is already charged for — selfServeBytes refuses that, and this
        // says it again where the rate is written, since a rate is money.
        $this->users->setBoughtSpace($user, max($bytes, $this->storage->limit($user)),
            max($blocks, StorageService::blocksFor($plan, (float) $gb)));
        // The clinic's own purchase, for the log an administrator reads.
        $now = max(0, (int) $user->refresh()->paid_blocks);
        if ($now !== $blocks) {
            $this->events->add($user->id, $user, 'space', (string) $blocks, (string) $now, StorageService::monthlyRate($plan, $now));
        }

        return $this->storage->settings($user->refresh());
    }

    /**
     * Move the clinic onto the plan it has paid for, with the blocks of space
     * its files need on top of it (App\Services\PlanService works both out).
     * The one place a clinic's own plan is written, as addSpace() is for its own
     * space, and only a paid order calls it (App\Services\OrderService::pay).
     *
     * It also takes back an ending the clinic had put on the subscription it is
     * leaving (App\Repositories\UserRepository::setPlan clears `ends_at`), which
     * is what makes buying a plan the way back for a clinic whose subscription
     * has already ended.
     *
     * The change starts a charging period there and then. That takes nothing
     * but the log line below: App\Services\BillingService reads the day a plan
     * was entered out of the account's own log, so writing the line IS
     * starting the period.
     *
     * @return array{plan: string, storage: array<string, mixed>}
     */
    public function changePlan(User $user, string $plan, int $blocks): array
    {
        $wasPlan = (string) $user->plan;
        $wasBlocks = max(0, (int) $user->paid_blocks);
        // Buying a plan takes back an ending the clinic had put on its
        // subscription (UserRepository::setPlan clears it). Written down like
        // every other change, and not only for the Log: it is the far end of a
        // stretch the clinic was not subscribed for, which is what keeps
        // App\Services\BillingService from billing the months it was gone.
        $wasEnding = $user->ends_at === null ? null
            : CarbonImmutable::parse((string) $user->ends_at)->subSecond()->format('Y-m-d');
        // Worked out while the row still reads as it does: an administrator's gift
        // is the room above what the old plan and blocks paid for.
        $allowance = PlanService::allowance($user, $plan, $blocks);
        $this->users->setPlan($user, $plan, $allowance, $blocks);
        $rate = StorageService::monthlyRate($plan, $blocks);
        // Two lines where a downgrade took space on, and the SPACE one goes first:
        // BillingService::steps() reads the log newest first and rewinds one field
        // per line, so the plan must be the newer of the two. The other way round,
        // the history it reconstructs pairs the new blocks with the old plan and
        // prices a period that never existed.
        if ($blocks !== $wasBlocks) {
            $this->events->add($user->id, $user, 'space', (string) $wasBlocks, (string) $blocks, $rate);
        }
        if ($wasEnding !== null) {
            $this->events->add($user->id, $user, 'end', $wasEnding, null, $rate);
        }
        // The clinic itself, as who did it: its own purchase, which is how the Log
        // tells it from a plan an administrator set (by_self). Nothing is written
        // where the plan did not move — a clinic coming back on the plan it left
        // buys a subscription, not a plan, and the log is a record of changes.

        if ($plan !== $wasPlan) {
            $this->events->add($user->id, $user, 'plan', $wasPlan, $plan, $rate);
        }

        // No refresh: setPlan() writes through this very row, so it already reads
        // as it now stands (unlike addSpace, where what is written is clamped).
        return ['plan' => $plan, 'storage' => $this->storage->settings($user)];
    }
}
