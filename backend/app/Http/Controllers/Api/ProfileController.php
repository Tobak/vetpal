<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Services\ProfileService;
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
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);
        $this->profile->changePassword($request, $request->user(), $data['password']);

        return response()->json(['message' => __('Your password was changed. Other devices were signed out.')]);
    }

    public function locale(Request $request): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(SetLocale::LOCALES)]]);

        return response()->json(['user' => $this->profile->setLocale($request->user(), $data['locale'])]);
    }

    public function storage(Request $request): JsonResponse
    {
        return response()->json(['storage' => $this->profile->storage($request->user())]);
    }

    /** The clinic's own space. The range it may choose is checked by App\Services\StorageService. */
    public function setStorage(Request $request): JsonResponse
    {
        return response()->json(['message' => __('Your space was saved.'),
            'storage' => $this->profile->setStorage($request->user(), $request->input('gb'))]);
    }
}
