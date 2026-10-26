<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ImpersonationRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Admin "log in as account": an administrator opens a support session inside
 * another account to see and do what that user sees and does.
 *
 * It is deliberately not a standing back door. Opening an account is a
 * two-step, single-use handshake started from the admin panel:
 *   1. mint()  — the admin asks to open an account; a one-time token is made,
 *                good for 60 seconds, for that admin and that account only.
 *   2. start() — the token is spent at once (it is cleared, so it can never be
 *                reused or shared) and the session becomes the target user's.
 * The admin's own id is kept in the session so stop() can return to it, and a
 * banner in the app keeps the impersonation visible the whole time. Every
 * session is written to the impersonations table: who, whom, start and end.
 *
 * Guardrails: only administrators may mint; an admin can't open their own
 * account or another administrator's; the account must be active.
 */
class ImpersonationService
{
    /** How long a freshly minted token lives before it's useless (seconds). */
    private const TOKEN_TTL = 60;

    public function __construct(private ImpersonationRepository $impersonations, private AuthService $auth) {}

    /** The admin asks to open account $targetId; returns a one-time token to spend with start(). */
    public function mint(User $admin, int $targetId): string
    {
        $target = User::find($targetId) ?? throw RecordException::notFound();
        if ($target->id === $admin->id) {
            throw new RecordException([__('You can\'t log in as your own account.')]);
        }
        if ($target->is_admin) {
            throw new RecordException([__('You can\'t log in as another administrator.')]);
        }
        if (! $target->active) {
            throw new RecordException([__('This account is deactivated. Activate it first to log in as it.')]);
        }
        $token = Str::random(64);
        $this->impersonations->mint($admin->id, $target->id, hash('sha256', $token), self::TOKEN_TTL);

        return $token;
    }

    /**
     * Spend the token and become the target user. Must be called by the admin
     * the token was minted for, while still signed in as that admin.
     * Returns the target's public user, with the impersonator shown on it.
     */
    public function start(Request $request, string $token): array
    {
        $admin = $request->user();
        $row = $this->impersonations->findLiveToken(hash('sha256', $token));
        if (! $row || (int) $row->admin_id !== (int) $admin->id) {
            throw new RecordException([__('This login link is invalid or has expired.')], 403);
        }
        $target = User::find($row->target_id);
        if (! $target || $target->is_admin || ! $target->active) { // changed since it was minted
            throw new RecordException([__('This account can no longer be opened.')], 403);
        }
        $this->impersonations->markStarted((int) $row->id, $request->ip());

        Auth::guard('web')->login($target);
        $request->session()->regenerate();              // new session id (kept data), so the admin's old one can't be replayed
        $request->session()->put('impersonator_id', $admin->id);
        $request->session()->put('impersonation_id', (int) $row->id);

        return $this->userWithImpersonator($target, $admin);
    }

    /** Return to the admin's own account. Called from within the impersonated session. */
    public function stop(Request $request): array
    {
        $adminId = $request->session()->get('impersonator_id');
        $rowId = $request->session()->get('impersonation_id');
        $admin = is_int($adminId) || is_string($adminId) ? User::find((int) $adminId) : null;
        if (! $admin || ! $admin->is_admin) {
            throw new RecordException([__('You are not viewing another account.')], 422);
        }
        if (is_int($rowId) || is_string($rowId)) {
            $this->impersonations->markEnded((int) $rowId);
        }

        Auth::guard('web')->login($admin);
        $request->session()->regenerate();
        $request->session()->forget(['impersonator_id', 'impersonation_id']);

        return $this->auth->publicUser($admin);
    }

    /** The admin behind the current (possibly impersonated) session, for the /user response; null if none. */
    public function impersonatorFor(Request $request): ?array
    {
        $adminId = $request->session()->get('impersonator_id');
        if (! is_int($adminId) && ! is_string($adminId)) {
            return null;
        }
        $admin = User::find((int) $adminId);

        return $admin ? ['id' => $admin->id, 'name' => $admin->name] : null;
    }

    /** The target's public user with the impersonating admin attached. */
    private function userWithImpersonator(User $target, User $admin): array
    {
        $public = $this->auth->publicUser($target);
        $public['impersonator'] = ['id' => $admin->id, 'name' => $admin->name];

        return $public;
    }
}
