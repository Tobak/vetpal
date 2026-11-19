<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Services\PlanService;
use App\Services\ProfileService;
use App\Services\SubscriptionService;
use App\Support\PasswordPolicy;
use App\Support\VatNumber;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's settings:
 *   PUT /user/details   {name, nickname}                            the name and what to call the reader: the email it signs in with never changes
 *   PUT /user/practice  {clinic_name, address, town, postal_code, phone, vat_number}  what the practice is called and the letterhead a prescription is printed on (the owner's)
 *   PUT /user/password  {current_password, password, password_confirmation}
 *   PUT /user/locale    {locale}                                   en | el | es | it
 *   GET /user/storage                                               what its files take, and the room it can add
 *   GET /user/sms                                                   how many SMS it has left, and what a package costs
 *   GET /user/plans                                                 the plans it may move to, and what each would cost it
 *   GET /user/bills                                                 what each month comes to, newest first
 *
 * Buying is not here: picking a package of SMS, more space or another plan
 * makes an order that is paid for first, which is
 * App\Http\Controllers\Api\OrderController.
 * Reading the counter and how full the space is stays a setting, and stays
 * open to the whole clinic.
 *
 * Sending one is not here: that belongs to an appointment or a reminder, and
 * is App\Http\Controllers\Api\NotifyController.
 */
class ProfileController extends Controller
{
    public function __construct(private ProfileService $profile) {}

    /**
     * The account's name, and what to call whoever is reading it — the one is
     * the practice's as often as a person's and heads what it prints, the
     * other is a first name and only ever greets. Its email is what it signs
     * in with and is not changed here — nor anywhere else in the app.
     *
     * The nickname may be left empty, which is the normal state of it, and an
     * app that sends nothing at all (an older one in a tab left open) leaves
     * whatever is stored alone.
     */
    public function details(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->merge(['name' => trim((string) $request->input('name'))]);
        if ($request->has('nickname')) {
            $request->merge(['nickname' => trim((string) $request->input('nickname'))]);
        }
        if ($request->has('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'nickname' => ['sometimes', 'nullable', 'string', 'max:50'],
            // An email sent along (an older app in a tab left open) has to be the
            // account's own: it is never a change, so it is refused, not ignored.
            'email' => ['sometimes', Rule::in([(string) $user->email])],
        ], ['email.in' => __('The email you sign in with can’t be changed here. Write to us and we will change it for you.')]);

        return response()->json(['message' => __('Your details were saved.'),
            'user' => $this->profile->updateDetails($user, $data['name'],
                $request->has('nickname') ? (string) ($data['nickname'] ?? '') : (string) $user->nickname)]);
    }

    /**
     * The practice's own details: **what it is called** [330], where it is,
     * how it is reached and its ΑΦΜ — what heads every prescription it prints.
     * The clinic's row, not the signed-in one — the route is the owner's — so
     * everyone working in the clinic reads and prints the same ones, and only
     * the account holder types them.
     *
     * Every box may be left empty: a practice that has not filled them in can
     * still write a prescription, and the sheet simply says less. An empty
     * `clinic_name` is the account's own name (App\Models\User::clinicName),
     * which is what every clinic that opened an account before the box existed
     * typed where the one name was. The ΑΦΜ is checked the way an owner's is
     * (App\Support\VatNumber), by the same words.
     */
    public function practice(Request $request): JsonResponse
    {
        foreach (['clinic_name', 'address', 'town', 'postal_code', 'vat_number'] as $field) {
            $request->merge([$field => trim((string) $request->input($field))]);
        }
        // Digits only, as the Registry's 'phone' type keeps them.
        $request->merge(['phone' => preg_replace('/\D/', '', (string) $request->input('phone'))]);
        $request->merge(['vat_number' => preg_replace('/^(EL|GR)/i', '', preg_replace('/[\s\-.]/', '', (string) $request->input('vat_number')))]);
        $data = $request->validate([
            // The same size as `name` in details() above: the two are names of
            // the same kind of thing, and one is the other's fallback.
            'clinic_name' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:150'],
            'town' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:20'],
            'vat_number' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail) {
                if ($value !== '' && ! VatNumber::isValid((string) $value)) {
                    $fail(__(":field: invalid VAT number ':value' (9 digits)",
                        ['field' => __('VAT number'), 'value' => $value]));
                }
            }],
        ]);

        return response()->json(['message' => __('Your details were saved.'),
            'user' => $this->profile->updatePractice($request->user()->clinicRow(), $data)]);
    }

    public function password(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            // What a password has to be: App\Support\PasswordPolicy, for every
            // place one is set. 'confirmed' is the box it is typed into twice.
            'password' => [...PasswordPolicy::rules((string) $user->email, (string) $user->name, (string) $user->nickname), 'confirmed'],
        ]);
        $this->profile->changePassword($request, $user, $data['password']);

        return response()->json(['message' => __('Your password was changed. Other devices were signed out.')]);
    }

    public function locale(Request $request): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(SetLocale::LOCALES)]]);

        return response()->json(['user' => $this->profile->setLocale($request->user(), $data['locale'])]);
    }

    /**
     * How full the clinic's space is. Read by anyone working in it, so it is
     * the clinic's row that is asked, not the signed-in one — a colleague's
     * own row carries no plan and no allowance.
     */
    public function storage(Request $request): JsonResponse
    {
        return response()->json(['storage' => $this->profile->storage($request->user()->clinicRow())]);
    }

    /**
     * The plans the clinic may move to, with what each costs it — the blocks
     * of space its own files would need on top included
     * (App\Services\PlanService). The owner's, like everything about the
     * money, and the service is injected per action as everywhere else.
     */
    public function plans(Request $request, PlanService $plans, SubscriptionService $subscriptions): JsonResponse
    {
        $clinic = $request->user()->clinicRow();

        return response()->json([
            'plans' => $plans->catalogue($clinic),
            // The month's trial, for a clinic that may still take one; null for
            // every other, so the card is drawn only where it is a real move.
            'trial' => $subscriptions->mayTrial($clinic) ? $plans->trialOffer($clinic) : null,
        ]);
    }

    /**
     * Start the month's trial: free, with what Clinic carries, and taken once
     * (App\Services\SubscriptionService::startTrial). Not a purchase either,
     * so there is no order and no payment page.
     */
    public function trial(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        $state = $subscriptions->startTrial($request->user()->clinicRow());

        return response()->json([
            'message' => __('Your trial has started. It ends on :date.', ['date' => $state['ends_at']]),
            'subscription' => $state,
        ]);
    }

    /**
     * Leave: the subscription ends with the charging period the clinic has
     * already paid for, so it keeps working until that day and nothing more is
     * ever charged (App\Services\SubscriptionService). Nothing is paid or
     * refunded, so there is no order and no payment page here either.
     */
    public function cancel(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        $state = $subscriptions->cancel($request->user()->clinicRow());

        return response()->json([
            'message' => __('Your subscription will end on :date.', ['date' => $state['ends_at']]),
            'subscription' => $state,
        ]);
    }

    /** Take it back, while there is still something to take back. */
    public function keep(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        return response()->json([
            'message' => __('Your subscription goes on.'),
            'subscription' => $subscriptions->keep($request->user()->clinicRow()),
        ]);
    }

    /**
     * What the clinic's months come to, newest first; the first is the month
     * that is running, and `next` the one after it (null where there is no
     * next month to charge).
     */
    public function bills(Request $request): JsonResponse
    {
        $clinic = $request->user()->clinicRow();

        return response()->json([
            'data' => $this->profile->bills($clinic),
            'next' => $this->profile->nextBill($clinic),
        ]);
    }

    /** How many SMS the clinic has left — never how many it has sent. */
    public function sms(Request $request): JsonResponse
    {
        return response()->json(['sms' => $this->profile->sms($request->user()->clinicRow())]);
    }
}
