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
 *   PUT /user/details   {name, email, current_password}            a new email needs the current password
 *   PUT /user/password  {current_password, password, password_confirmation}
 *   PUT /user/locale    {locale}                                   en | el | es | it
 *   GET /user/storage                                               what its files take, and the room it can add
 *   PUT /user/storage   {gb}                                        at least its plan's space; nothing is charged yet
 */
class ProfileController extends Controller
{
    public function __construct(private ProfileService $profile) {}

    public function details(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email'))), 'name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            // Whoever finds a signed-in computer can't take over the account by changing its email.
            'current_password' => [Rule::requiredIf($request->input('email') !== $user->email), 'nullable', 'string', 'current_password:sanctum'],
        ], ['email.unique' => __('An account with this email already exists.')]);

        return response()->json(['message' => __('Your details were saved.'), 'user' => $this->profile->updateDetails($user, $data['name'], $data['email'])]);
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
