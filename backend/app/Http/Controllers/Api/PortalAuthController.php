<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Services\PortalAuthService;
use App\Support\ClearCachedFiles;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The way into the owners' portal (App\Services\PortalAuthService):
 *
 *   POST   /portal/password-link        «send me a link» — the whole of signing up
 *   GET    /portal/password/{token}     what a link is for (a read: it spends nothing)
 *   POST   /portal/password/{token}     choose a password; signed in on the spot
 *   POST   /portal/login                sign in
 *   POST   /portal/logout
 *   GET    /portal/me                   who is signed in
 *   PUT    /portal/me                   their own name
 *   PUT    /portal/me/locale            the language they read in
 *   PUT    /portal/me/password          a new password (the other devices go)
 *   DELETE /portal/me                   close the account
 *
 * The four public ones are throttled hard: there is an account at the end of
 * them and no session to hold a guess down.
 */
class PortalAuthController extends Controller
{
    /**
     * «Send me a link». The answer never says whether the address is known,
     * so this can't be used to find out who is a vet's client — which is why
     * it is 202 and a sentence rather than anything about an account.
     */
    public function link(Request $request, PortalAuthService $auth): JsonResponse
    {
        $auth->requestLink($request->input('email'));

        return response()->json(['message' => __('If a clinic has that address on your record, a link is on its way to it.')], 202);
    }

    public function look(PortalAuthService $auth, string $token): JsonResponse
    {
        return response()->json($auth->look($token));
    }

    public function setPassword(Request $request, PortalAuthService $auth, string $token): JsonResponse
    {
        // The address is the link's own, so the policy is told it (a password may
        // not be built out of it) without the asker being able to name another.
        $address = $auth->look($token)['email'];
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'password' => [...PasswordPolicy::rules($address, (string) $request->input('name')), 'confirmed'],
        ]);

        return ClearCachedFiles::on($request, response()->json(['user' => $auth->setPassword($request, $token, $data['name'], $data['password'])], 201));
    }

    public function login(Request $request, PortalAuthService $auth): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $user = $auth->login($request, $credentials['email'], $credentials['password']);
        if (! $user) {
            return response()->json(['message' => __('These credentials do not match our records.')], 422);
        }

        return ClearCachedFiles::on($request, response()->json(['user' => $user]));
    }

    public function logout(Request $request, PortalAuthService $auth): Response
    {
        $auth->logout($request);

        return ClearCachedFiles::on($request, response()->noContent());
    }

    public function me(PortalAuthService $auth): JsonResponse
    {
        return response()->json(['user' => $auth->publicUser($auth->current())]);
    }

    public function details(Request $request, PortalAuthService $auth): JsonResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        return response()->json(['message' => __('Your details were saved.'),
            'user' => $auth->updateDetails($auth->current(), $data['name'])]);
    }

    public function locale(Request $request, PortalAuthService $auth): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(SetLocale::LOCALES)]]);

        return response()->json(['user' => $auth->saveLocale($auth->current(), $data['locale'])]);
    }

    public function password(Request $request, PortalAuthService $auth): JsonResponse
    {
        $user = $auth->current();
        $request->validate([
            // The portal guard, not the clinic's: whoever is signed in here.
            'current_password' => ['required', 'string', 'current_password:portal'],
            'password' => [...PasswordPolicy::rules((string) $user->email, (string) $user->name), 'confirmed'],
        ]);
        $auth->changePassword($request, $user, (string) $request->input('password'));

        return response()->json(['message' => __('Your password was changed. Other devices were signed out.')]);
    }

    /** The owner closes their own way in. Nothing of a clinic's records is touched. */
    public function close(Request $request, PortalAuthService $auth): JsonResponse
    {
        $auth->closeAccount($request, $auth->current());

        return response()->json(['message' => __('Your portal account was closed.')]);
    }
}
