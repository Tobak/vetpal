<?php

namespace App\Http\Controllers;

use App\Exceptions\RecordException;
use App\Services\AuthService;
use App\Services\PortalAuthService;
use App\Services\SettingService;
use App\Support\ClearCachedFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The login form, posted the way browsers understand it: a real POST that ends
 * in a redirect to the app. The API's /api/login does the same work over JSON
 * (and still serves the tests and anything else), but a password manager only
 * offers to save what it saw submitted and landed on — Chrome ignores both the
 * Credential Management API and a form taken out of the page by a route change.
 * So the login page submits here, and we send the browser on.
 *
 * Where to send it comes from the app itself: the form carries its base path
 * ("/vetpal/" served by Apache, "/" under `ng serve`) and the page that asked
 * for the login. Both are paths of our own or they are ignored, so this can
 * never redirect off the site.
 *
 * The owners' portal signs in here too (portal(), posted to /portal-login),
 * on the 'portal' guard and landing inside the portal: the same shape, so the
 * two can't drift apart in how they redirect, and the base and return paths
 * are checked by the same two methods.
 */
class LoginController extends Controller
{
    /** Where a non-administrator lands while the site is in maintenance (app route). */
    private const MAINTENANCE = 'maintenance';

    /** The owners' portal, below the app's own base (app route). */
    private const PORTAL = 'portal';

    /** A path of ours: one leading slash, then the characters a path may hold. */
    private const PATH = '#^/(?!/)[A-Za-z0-9._~\-/]*$#';

    public function __construct(private AuthService $auth, private SettingService $settings) {}

    /**
     * The token for the form's hidden field. Readable same-origin only, like the
     * rest of the app's calls, and it starts the session the token belongs to.
     */
    public function token(): JsonResponse
    {
        return response()->json(['token' => csrf_token()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $fields = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        if ($fields->fails()) {
            return $this->backToLogin($request, '1');
        }
        $credentials = $fields->validated();
        try {
            $user = $this->auth->login($request, $credentials['email'], $credentials['password'], $request->boolean('remember'));
        } catch (RecordException) { // deactivated by an administrator
            return $this->backToLogin($request, 'inactive');
        }
        if (! $user) {
            return $this->backToLogin($request, '1');
        }

        // In maintenance only administrators get the app; everyone else is sent
        // straight to the maintenance page rather than through it.
        if ($this->settings->maintenance() && ! ($user['is_admin'] ?? false)) {
            return $this->toApp($this->base($request).self::MAINTENANCE);
        }

        return ClearCachedFiles::on($request, $this->toApp($this->base($request).$this->wanted($request)));
    }

    /**
     * The owners' portal's login, posted by the browser for the reason the
     * clinic's is: a password manager offers to save only a form it saw
     * submitted and landed on.
     *
     * It is the same shape, on the other guard — so the two can't drift apart
     * in how they redirect, and an owner can never be signed in to a clinic by
     * posting to the wrong address. Where it lands is the portal's own page,
     * below the app's base, and only ever a path of ours.
     */
    public function portal(Request $request, PortalAuthService $portal): RedirectResponse
    {
        $fields = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        if ($fields->fails()) {
            return $this->backToPortal($request, '1');
        }
        $credentials = $fields->validated();
        try {
            $user = $portal->login($request, $credentials['email'], $credentials['password']);
        } catch (RecordException) { // no clinic lists the address any more
            return $this->backToPortal($request, 'unlisted');
        }
        if (! $user) {
            return $this->backToPortal($request, '1');
        }
        // In maintenance the portal is closed as the clinics are, and its own page
        // says so; there is no administrator among owners to let through.
        if ($this->settings->maintenance()) {
            return $this->toApp($this->base($request).self::MAINTENANCE);
        }

        return ClearCachedFiles::on($request, $this->toApp($this->base($request).$this->portalWanted($request)));
    }

    /** The portal's login page again, saying what went wrong. */
    private function backToPortal(Request $request, string $failed): RedirectResponse
    {
        $query = ['failed' => $failed];
        if (($wanted = $this->portalWanted($request)) !== self::PORTAL) {
            $query['return'] = '/'.$wanted;
        }

        return $this->toApp($this->base($request).self::PORTAL.'/login?'.http_build_query($query));
    }

    /** Where they were headed inside the portal; the portal's own first page by default. */
    private function portalWanted(Request $request): string
    {
        $wanted = $this->wanted($request);

        // Only ever a page of the portal: an owner's session must not be sent into
        // the clinic app, where every request of theirs would be refused anyway.
        return $wanted === self::PORTAL || str_starts_with($wanted, self::PORTAL.'/') ? $wanted : self::PORTAL;
    }

    /** The login page again, saying what went wrong, keeping where they were headed. */
    private function backToLogin(Request $request, string $failed): RedirectResponse
    {
        $query = ['failed' => $failed];
        if ($wanted = $this->wanted($request)) {
            $query['return'] = '/'.$wanted;
        }

        return $this->toApp($this->base($request).'login?'.http_build_query($query));
    }

    /**
     * A path of the app's own, as the Location header: redirect()->to() would read it
     * as relative to where the backend is served (…/backend/public) and prefix that.
     * The browser resolves it against the address it asked for, which is the app's.
     */
    private function toApp(string $path): RedirectResponse
    {
        return new RedirectResponse($path);
    }

    /** Where the app is served from, as the app itself gave it; "/" if it gave nonsense. */
    private function base(Request $request): string
    {
        $base = (string) $request->input('base', '/');

        return rtrim(preg_match(self::PATH, $base) ? $base : '/', '/').'/';
    }

    /** The page that asked for the login, without its leading slash; empty for the start page. */
    private function wanted(Request $request): string
    {
        $wanted = (string) $request->input('return', '');

        return preg_match(self::PATH, $wanted) ? ltrim($wanted, '/') : '';
    }
}
