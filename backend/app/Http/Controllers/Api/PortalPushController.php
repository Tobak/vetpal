<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Controller;
use App\Repositories\PushSubscriptionRepository;
use App\Services\PortalAuthService;
use App\Services\PortalPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An owner's own device, listed or unlisted:
 *
 *   GET  /portal/push       how many devices this account has listed
 *   POST /portal/push       this browser would like to be told
 *   POST /portal/push/off   it would not, any more
 *
 * The second of those is a POST and not a DELETE for one reason: an endpoint
 * is a long URL and it belongs in a body, not in a query string that every
 * access log on the way keeps a copy of.
 *
 * It is the portal's **third** write and, like the other two, writes nothing
 * of any clinic's: a subscription belongs to the reader's account and to no
 * practice. Both are idempotent — subscribing twice from one browser replaces
 * the row (the endpoint's hash is unique), unsubscribing something already
 * gone is a 204 — because the app re-sends what it has whenever it opens
 * (frontend/src/app/core/push.ts), and a device that comes back is not a
 * second device.
 *
 * What the browser hands over is taken as **opaque**: an endpoint is a URL at
 * the browser maker's own push service and the two keys are base64url of a
 * fixed length. Nothing here reads or trusts any of it beyond its shape, and
 * the account it is filed under is the signed-in one and never anything in
 * the body.
 *
 * Thin, and the services are injected per action rather than in the
 * constructor — safe under Octane, no stale per-request state.
 */
class PortalPushController extends Controller
{
    /** As long an endpoint as anybody's push service writes, with room to spare. */
    private const MAX_ENDPOINT = 1000;

    /** The device's public key and the shared secret, base64url, as the browser gives them. */
    private const MAX_KEY = 255;

    public function store(Request $request, PortalAuthService $auth, PushSubscriptionRepository $devices): Response
    {
        // Without a key pair nothing could ever be sent to this row, so it is
        // not kept: the app does not ask in that case either (the account's
        // `push_key` is null) and this is the door being shut as well.
        if (! PortalPushService::enabled()) {
            throw new RecordException([__('Notifications are not switched on here.')], 404);
        }
        $data = $request->validate([
            // https only: a push service that is not one is not a push service.
            'endpoint' => ['required', 'string', 'url:https', 'max:'.self::MAX_ENDPOINT],
            'keys.p256dh' => ['required', 'string', 'max:'.self::MAX_KEY],
            'keys.auth' => ['required', 'string', 'max:'.self::MAX_KEY],
        ]);

        $devices->put((int) $auth->current()->id, $data['endpoint'],
            $data['keys']['p256dh'], $data['keys']['auth']);

        return response()->noContent();
    }

    /**
     * Off. The account is in the where as well as the endpoint
     * (App\Repositories\PushSubscriptionRepository::forget): an endpoint is
     * not a secret, and nobody signed in as one reader may switch off
     * another's device.
     */
    public function off(Request $request, PortalAuthService $auth, PushSubscriptionRepository $devices): Response
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:'.self::MAX_ENDPOINT],
        ]);
        $devices->forget((int) $auth->current()->id, $data['endpoint']);

        return response()->noContent();
    }

    /**
     * Whether this account has any device listed at all. The switch on the
     * settings page is about **this** browser and answers that itself; this
     * is the line beside it that says whether there are others.
     */
    public function index(PortalAuthService $auth, PushSubscriptionRepository $devices): JsonResponse
    {
        return response()->json(['devices' => $devices->countFor((int) $auth->current()->id)]);
    }
}
