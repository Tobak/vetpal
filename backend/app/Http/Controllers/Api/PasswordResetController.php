<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PasswordResetService;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A clinic account's forgotten password (App\Services\PasswordResetService):
 *
 *   POST /password-link            «send me a link» — the answer is the same for any address
 *   GET  /password-reset/{token}   which address a link is for (a read: it spends nothing)
 *   POST /password-reset/{token}   the new password; every session of the account ends
 *
 * All three are public — whoever asks has forgotten how to sign in — and
 * throttled hard, there being no session to hold a guess down.
 */
class PasswordResetController extends Controller
{
    /** 202 and a sentence, never anything about an account: that is the whole point of it. */
    public function link(Request $request, PasswordResetService $resets): JsonResponse
    {
        $resets->requestLink($request->input('email'));

        return response()->json(['message' => __('If an account signs in with that address, a link is on its way to it.')], 202);
    }

    public function look(PasswordResetService $resets, string $token): JsonResponse
    {
        return response()->json($resets->look($token));
    }

    public function reset(Request $request, PasswordResetService $resets, string $token): JsonResponse
    {
        // The address is the link's own, so the policy is told it (a password may
        // not be built out of it) without the asker being able to name another.
        $email = $resets->look($token)['email'];
        $data = $request->validate(['password' => [...PasswordPolicy::rules($email), 'confirmed']]);
        $resets->reset($token, $data['password']);

        return response()->json(['message' => __('Your password was changed. Sign in with the new one.')]);
    }
}
