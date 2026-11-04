<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PortalAuthService;
use App\Services\PortalService;
use App\Support\SendsFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What an animal's owner reads in the portal (App\Services\PortalService):
 *
 *   GET /portal/pets                        their pets at every clinic, and what is coming
 *   GET /portal/pets/{clinic}/{id}          one pet: appointments, reminders, visits, files
 *   GET /portal/pets/{clinic}/{id}/photo    the animal's picture
 *   GET /portal/files/{id}[?download=1]     a file the vet shared with them
 *
 * Every action starts by asking who the reader is in the clinics' own terms
 * (App\Support\PortalOwner) and hands that to the service, which can read
 * nothing else: the clinic in the address is checked against that answer, not
 * trusted, so a code that is not theirs is a 404 like any other unknown one.
 *
 * There is nothing here that writes into a clinic's records, and no route
 * that could.
 */
class PortalController extends Controller
{
    // How a shared file's bytes leave, the same way a clinic's do (App\Support\SendsFiles).
    use SendsFiles;

    public function pets(PortalAuthService $auth, PortalService $portal): JsonResponse
    {
        return response()->json($portal->home($portal->who($auth->current())));
    }

    public function pet(PortalAuthService $auth, PortalService $portal, int $clinic, string $id): JsonResponse
    {
        return response()->json($portal->petPage($portal->who($auth->current()), $clinic, $id));
    }

    /** The animal's own picture — not a shared file: the tick has no say in it. */
    public function photo(PortalAuthService $auth, PortalService $portal, int $clinic, string $id): StreamedResponse
    {
        return $this->sendFile($portal->petPhoto($portal->who($auth->current()), $clinic, $id), immutable: false);
    }

    /**
     * A file the vet shared. Immutable: the address always means this file, so
     * the owner's browser may keep it rather than fetch it on every view —
     * privately, no shared cache (App\Support\SendsFiles).
     */
    public function file(Request $request, PortalAuthService $auth, PortalService $portal, int $id): StreamedResponse
    {
        $file = $portal->sharedFile($portal->who($auth->current()), $id);

        return $this->sendFile($file, $request->boolean('download'), immutable: true);
    }
}
