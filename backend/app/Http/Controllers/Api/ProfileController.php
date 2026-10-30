<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Services\ProfileService;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's settings:
 *   PUT /user/details   {name}                                      the name only: the email it signs in with never changes
 *   PUT /user/password  {current_password, password, password_confirmation}
 *   PUT /user/locale    {locale}                                   en | el | es | it
 *   GET /user/storage                                               what its files take, and the room it can add
 *   PUT /user/storage   {gb}                                        at least its plan's space; nothing is charged yet
 *   GET /user/sms                                                   how many SMS it has left, and what a package costs
 *   POST /user/sms      {sms}                                       order one of the packages; nothing is charged yet
 *   GET /user/bills                                                 what each month comes to, newest first
 *
 * Sending one is not here: that belongs to an appointment or a reminder, and
 * is App\Http\Controllers\Api\NotifyController.
 */
class ProfileController extends Controller
{
    public function __construct(private ProfileService $profile) {}

    /** The account's name. Its email is what it signs in with and is not changed here — nor anywhere else in the app. */
    public function details(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->merge(['name' => trim((string) $request->input('name'))]);
        if ($request->has('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // An email sent along (an older app in a tab left open) has to be the
            // account's own: it is never a change, so it is refused, not ignored.
            'email' => ['sometimes', Rule::in([(string) $user->email])],
        ], ['email.in' => __('The email you sign in with can’t be changed here. Write to us and we will change it for you.')]);

        return response()->json(['message' => __('Your details were saved.'), 'user' => $this->profile->updateDetails($user, $data['name'])]);
    }

    public function password(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            // What a password has to be: App\Support\PasswordPolicy, for every
            // place one is set. 'confirmed' is the box it is typed into twice.
            'password' => [...PasswordPolicy::rules((string) $user->email, (string) $user->name), 'confirmed'],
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

    /** The clinic's own space. The range it may choose is checked by App\Services\StorageService. */
    public function setStorage(Request $request): JsonResponse
    {
        return response()->json(['message' => __('Your space was saved.'),
            'storage' => $this->profile->setStorage($request->user()->clinicRow(), $request->input('gb'))]);
    }

    /** What the clinic's months come to, newest first; the first is the month that is running. */
    public function bills(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->profile->bills($request->user()->clinicRow())]);
    }

    /** How many SMS the clinic has left — never how many it has sent. */
    public function sms(Request $request): JsonResponse
    {
        return response()->json(['sms' => $this->profile->sms($request->user()->clinicRow())]);
    }

    /** A package of SMS the clinic orders. Which packages exist is checked by App\Services\SmsService. */
    public function orderSms(Request $request): JsonResponse
    {
        return response()->json(['message' => __('Your SMS were added.'),
            'sms' => $this->profile->orderSms($request->user()->clinicRow(), $request->input('sms'))]);
    }
}
