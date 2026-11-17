<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppointmentRequestService;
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
 *   POST   /portal/pets/{clinic}/{id}/request  ask that clinic for an appointment
 *   DELETE /portal/requests/{clinic}/{id}      take the ask back, unanswered
 *
 * Every action starts by asking who the reader is in the clinics' own terms
 * (App\Support\PortalOwner) and hands that to the service, which can read
 * nothing else: the clinic in the address is checked against that answer, not
 * trusted, so a code that is not theirs is a 404 like any other unknown one.
 *
 * Nothing here writes into a clinic's **records**. The one row an owner may
 * create is a **request**, which is their ask and not a record of anything
 * the clinic did: it is never an appointment, is on no calendar, and the
 * clinic is free to decline it.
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

    /**
     * One pet's clinical history as a sheet the owner prints — the same
     * document the clinic hands over (App\Services\DocumentService::history),
     * read the portal's way and without a word the clinic wrote to itself.
     */
    public function history(PortalAuthService $auth, PortalService $portal, int $clinic, string $id): JsonResponse
    {
        return response()->json($portal->history($portal->who($auth->current()), $clinic, $id));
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

    /**
     * Asking the clinic for an appointment — the one thing out here that
     * creates a row, and the reason the rule above is worded as it is: this
     * writes no record of anything the clinic *did*. The clinic and the pet
     * are checked against who the reader was worked out to be, never taken on
     * the request's word.
     */
    public function requestAppointment(Request $request, PortalAuthService $auth, PortalService $portal,
        AppointmentRequestService $requests, int $clinic, string $id): JsonResponse
    {
        $made = $requests->make($portal->who($auth->current()), $clinic, $id, [
            'preferred_date' => $request->input('preferred_date'),
            'second_date' => $request->input('second_date'),
            'part_of_day' => $request->input('part_of_day'),
            'urgency' => $request->input('urgency'),
            'reason' => $request->input('reason'),
        ]);

        return response()->json([
            // Nothing here says «booked»: the clinic has not answered yet, and
            // the wording has to match what happened (SKILLS §4).
            'message' => __('Your request has been sent. The clinic will confirm the time.'),
            'data' => $made,
        ], 201);
    }

    /** Taking an ask back, while the clinic has not answered it. */
    public function withdrawRequest(PortalAuthService $auth, PortalService $portal,
        AppointmentRequestService $requests, int $clinic, string $id): JsonResponse
    {
        $requests->withdraw($portal->who($auth->current()), $clinic, $id);

        return response()->json(['message' => __('Your request has been withdrawn.')]);
    }
}
