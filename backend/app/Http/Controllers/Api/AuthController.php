<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuthService;
use App\Services\ImpersonationService;
use App\Services\ScanRelayService;
use App\Support\ClearCachedFiles;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Session (cookie) login for the Angular app via Sanctum's SPA
 * authentication. The app first calls /sanctum/csrf-cookie, then posts here.
 */
class AuthController extends Controller
{
    public function __construct(private AuthService $auth, private ImpersonationService $impersonation) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $user = $this->auth->login($request, $credentials['email'], $credentials['password'], $request->boolean('remember'));
        if (! $user) {
            return response()->json(['message' => __('These credentials do not match our records.')], 422);
        }

        return ClearCachedFiles::on($request, response()->json(['user' => $user]));
    }

    /** A new account, with an empty clinic of its own; signed in on success. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            // The same policy as everywhere else (App\Support\PasswordPolicy).
            'password' => [...PasswordPolicy::rules(mb_strtolower(trim((string) $request->input('email'))), (string) $request->input('name')), 'confirmed'],
        ]);
        $user = $this->auth->register($request, trim($data['name']), mb_strtolower(trim($data['email'])), $data['password']);
        if (! $user) {
            return response()->json(['message' => __('An account with this email already exists.'),
                'errors' => ['email' => [__('An account with this email already exists.')]]], 422);
        }

        return response()->json(['user' => $user], 201);
    }

    public function logout(Request $request, ScanRelayService $relay): Response
    {
        // A phone lent to this session as its scanner [455] stops with it.
        if ($request->user() && $request->hasSession()) {
            $relay->closeSession($request->user(), $request->session()->getId());
        }
        $this->auth->logout($request);

        return ClearCachedFiles::on($request, response()->noContent());
    }

    public function user(Request $request): JsonResponse
    {
        $user = $this->auth->publicUser($request->user());
        // So the app shows the "viewing as" banner and a way back when an admin has opened this account.
        if ($impersonator = $this->impersonation->impersonatorFor($request)) {
            $user['impersonator'] = $impersonator;
        }

        return response()->json(['user' => $user]);
    }
}
