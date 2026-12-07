<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Support\AppUrl;
use App\Support\SignOut;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Session (cookie) login for the Angular app, via Sanctum's SPA authentication. */
class AuthService
{
    public function __construct(private UserRepository $users, private ReferenceDataService $referenceData,
        private SubscriptionService $subscriptions, private PasswordResetService $resets) {}

    /** Sign in and start a fresh session; null if the credentials are wrong. */
    public function login(Request $request, string $email, string $password, bool $remember): ?array
    {
        if (! Auth::guard('web')->attempt(['email' => $email, 'password' => $password], $remember)) {
            return null;
        }
        // Deactivated by an administrator — the clinic as well as the person, as
        // App\Http\Middleware\EnsureActiveAccount asks it. Closing an account closes
        // the clinic, so a colleague invited into it is turned away here rather than
        // signed in to a session every later request would refuse.
        if (! $request->user()->active || ! $request->user()->clinicRow()->active) {
            Auth::guard('web')->logout();
            throw new RecordException([__('This account is deactivated. Contact us to activate it.')], 403);
        }
        $request->session()->regenerate(); // new session ID after login (session fixation)
        $this->markSession($request, $request->user());
        $this->keepLocale($request, $request->user());

        return $this->publicUser($request->user());
    }

    /**
     * The app opens in the language the login page was in: what was chosen
     * there becomes the account's, rather than the account's older choice
     * taking the page back from under whoever just picked it.
     */
    private function keepLocale(Request $request, User $user): void
    {
        $locale = SetLocale::asked($request);
        if ($locale !== null && $locale !== $user->locale) {
            $this->users->update($user, ['locale' => $locale]);
        }
    }

    /**
     * A new account with a clinic of its own — empty, but for the standard
     * species and breeds, its name and what to call its holder — and **no password**: the address is sent a link to
     * choose one (App\Services\PasswordResetService::welcome), so an account
     * is only ever opened by whoever reads mail there. Nobody is signed in.
     *
     * Says nothing back, and the caller must not either: an address that is
     * already an account is sent an ordinary «choose a new password» link
     * instead — its owner may well have forgotten — so the page reads the
     * same whoever's address it was. A message that does not go takes the
     * new account back with it, so the same address can simply sign up again.
     */
    public function register(Request $request, string $name, string $email, string $clinicName, string $nickname): void
    {
        if ($this->users->existsByEmail($email)) {
            $this->resets->requestLink($email);

            return;
        }
        try {
            DB::transaction(function () use ($request, $name, $email, $clinicName, $nickname) {
                // A password nobody knows: the link replaces it.
                $user = $this->users->create($name, $email, Str::random(64));
                $this->users->update($user, ['clinic_name' => $clinicName, 'nickname' => $nickname]);
                // In the language the page was in, as the first room is.
                Tenant::act($user->id, fn () => $this->referenceData->seedIfEmpty(app()->getLocale()));
                $this->keepLocale($request, $user);
                $this->resets->welcome($user);
            });
        } catch (Throwable $e) {
            report($e); // a mail server refusing, or the same address signing up twice at once
        }
    }

    /**
     * Write down the session this person is now on [285]: the one «one login
     * per account» lets through (App\Http\Middleware\EnsureSingleSession),
     * and so the one that puts any other out.
     *
     * Called wherever a clinic session **begins or is renewed** and nowhere
     * else — a sign-in, a new account, an invited colleague's first moment
     * (App\Services\ClinicUserService) and a password change
     * (App\Services\ProfileService), all four of which regenerate the id and
     * would otherwise leave the row pointing at a session that no longer
     * exists: the reader would be put out by their own last act.
     *
     * It is written whether the setting is on or not. Stamping is bookkeeping
     * and the setting is a **rule about** it, so switching the rule on has to
     * be something that takes effect at once rather than a day later; and a
     * stamp nobody reads costs one UPDATE at a sign-in.
     *
     * Not an impersonation, which is an administrator looking at an account
     * and never that account signing in: nothing stamps there, and the
     * middleware lets such a session by for that very reason.
     */
    public function markSession(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $this->users->stampSession($user->id, $request->session()->getId());
        }
    }

    /** Out of the clinic, and nothing else: the same browser's portal login stays (App\Support\SignOut). */
    public function logout(Request $request): void
    {
        SignOut::from($request, 'web');
    }

    /**
     * What the app may know about a user (never the password hash).
     *
     * The plan is the **clinic's**, not the row's: a colleague invited into
     * one has no plan of their own, and the app would otherwise show them
     * the wrong name for the clinic they are working in. is_owner is what
     * the app hides the money behind, as the server does
     * (App\Http\Middleware\EnsureClinicOwner), and clinic is its name, so a
     * colleague can see whose records they are in.
     */
    public function publicUser(User $user): array
    {
        $clinic = $user->clinicRow();

        return ['id' => $user->id, 'name' => $user->name,
            // What to call whoever is reading: the signed-in row's own, where
            // name is the clinic's as often as a person's and plan below is
            // the clinic's always. Null until they have said; the dashboard's
            // greeting falls back to name.
            'nickname' => $user->nickname, 'email' => $user->email, 'locale' => $user->locale,
            'plan' => $clinic->plan ?? 'basic', 'is_admin' => (bool) $user->is_admin,
            // What the practice is called [330]: its own name where it has
            // given one, the account's otherwise (User::clinicName). This is
            // the clinic **as it is named** — the rail, the conversation's
            // head — and the one key the app reads for it.
            'is_owner' => $user->isOwner(), 'clinic' => $clinic->clinicName(),
            // Whether the dashboard draws the quick start: the account holder's
            // until they put it away (App\Services\QuickStartService), so the
            // dashboard asks for nothing once it is.
            'quick_start' => $user->isOwner() && ! $user->quick_start_hidden,
            // The practice's letterhead, the clinic's like its name: read by the
            // settings page that sets it, and by anything that says in writing
            // where the clinic is. A colleague reads it too — they print the
            // same prescriptions. `clinic_name` is what is **stored** and not
            // what is shown (`clinic` above): the box on the settings page is
            // empty until the owner types in it, and offers to fill nothing in
            // on their behalf.
            'practice' => ['clinic_name' => $clinic->clinic_name,
                'address' => $clinic->address, 'town' => $clinic->town,
                'postal_code' => $clinic->postal_code, 'phone' => $clinic->phone,
                'vat_number' => $clinic->vat_number],
            // Where the owners' portal is (AppUrl::portal — a setting, never the
            // request's own host live): what the clinic's poster QR code opens.
            'portal_url' => AppUrl::portal()]
            // Whether the clinic is leaving, and when: the bar, the guard and the
            // page a stopped clinic is held at are drawn from this, and a
            // colleague reads it too, so it rides on the payload every page
            // already has rather than on a route of the owner's.
            + $this->subscriptions->state($clinic);
    }

    /**
     * Create the first login, with the standard species and breeds, if it
     * doesn't exist. Returns the password when one was generated (so it can
     * be shown once), otherwise null.
     */
    public function ensureAdmin(string $email, ?string $password): ?string
    {
        if ($this->users->existsByEmail($email)) {
            return null;
        }
        $generated = $password ? null : Str::password(16, symbols: false);
        $user = $this->users->create('Administrator', $email, $password ?: $generated);
        Tenant::act($user->id, fn () => $this->referenceData->seedIfEmpty());

        return $generated;
    }
}
