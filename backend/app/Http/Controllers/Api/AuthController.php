<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuthService;
use App\Services\ImpersonationService;
use App\Services\ScanRelayService;
use App\Services\SettingService;
use App\Support\ClearCachedFiles;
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

    /**
     * A new account, with an empty clinic of its own, and a link to choose its
     * password sent to the address (AuthService::register). 202 and the same
     * sentence for any address: a page that said «already an account» would
     * tell anyone who uses VetPal. Only while the administrators have sign-up
     * open: otherwise a 404, as if there were no such route.
     */
    public function register(Request $request, SettingService $settings): JsonResponse
    {
        abort_unless($settings->registration(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // What the practice is called [330] and what the dashboard calls the
            // person: both asked up front, so neither falls back to the name.
            'clinic_name' => ['required', 'string', 'max:100'],
            'nickname' => ['required', 'string', 'max:50'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);
        $this->auth->register($request, trim($data['name']), mb_strtolower(trim($data['email'])),
            trim($data['clinic_name']), trim($data['nickname']));

        return response()->json(['message' => __('Check your email: a link to choose your password is on its way.')], 202);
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
