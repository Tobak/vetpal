<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ClinicUserService;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The people who work in a clinic (App\Services\ClinicUserService).
 *
 * Five routes are the owner's, and need a login like everything else — and
 * App\Http\Middleware\EnsureClinicOwner besides, since who may sign in to a
 * clinic is the account holder's to decide, not a colleague's:
 *   GET    /user/people                    who works here, and who is still being waited on
 *   POST   /user/people                    ask an address to join
 *   DELETE /user/people/{id}               remove a colleague
 *   DELETE /user/invitations/{id}          take back an invitation
 *   POST   /user/invitations/{id}/resend   send the link again
 *   GET    /veterinarians/{id}/account                      a vet's card [441][442]
 *   POST   /veterinarians/{id}/account/invite|cancel|link
 *
 * and one everybody in the clinic reads, a single word and nothing else [443][446]:
 *   GET    /veterinarians/{id}/standing      account | invited | none
 *
 * The other two are **public**, and have to be: whoever opens the link out
 * of their mail has no account here — that is the point of the link. They
 * carry no clinic and no code, only the token:
 *   GET  /invitation/{token}          what this link is for, so the page can ask properly
 *   POST /invitation/{token}/accept   a name and a password: the account is made
 *
 * The reading one is separate from the accepting one on purpose, as with an
 * owner's confirmation link: mail readers, scanners and link checkers follow
 * a link in a message by themselves, and making an account on a GET would
 * have them answering for the person. Both are throttled harder than the
 * owner's pair, there being no session to hold a guess down and an account
 * at the end of this one.
 */
class ClinicUserController extends Controller
{
    /** Who works here, and which addresses are still being waited on. */
    public function index(Request $request, ClinicUserService $people): JsonResponse
    {
        return response()->json($people->people($request->user()));
    }

    /** Ask an address to join the clinic. */
    public function invite(Request $request, ClinicUserService $people): JsonResponse
    {
        $sent = $people->invite($request->user(), $request->input('email'));

        return response()->json([
            'message' => __('An invitation was sent to :email.', ['email' => $sent['email']]),
            ...$people->people($request->user()),
        ]);
    }

    /** Send the link again, to the address the invitation is for. */
    public function resend(Request $request, ClinicUserService $people, int $id): JsonResponse
    {
        $sent = $people->resend($request->user(), $id);

        return response()->json([
            'message' => __('The invitation to :email was sent again.', ['email' => $sent['email']]),
            ...$people->people($request->user()),
        ]);
    }

    /** Take back an invitation nobody has answered. */
    public function cancel(Request $request, ClinicUserService $people, int $id): JsonResponse
    {
        $people->cancel($request->user(), $id);

        return response()->json([
            'message' => __('The invitation was taken back.'),
            ...$people->people($request->user()),
        ]);
    }

    /** Remove a colleague: their login goes and they are signed out at once. */
    public function remove(Request $request, ClinicUserService $people, int $id): JsonResponse
    {
        $name = $people->remove($request->user(), $id);

        return response()->json([
            'message' => __(':name no longer has access to this clinic.', ['name' => $name]),
            ...$people->people($request->user()),
        ]);
    }

    /** What a vet's card says about signing in [441] — the account holder's to read [442]. */
    public function vetAccount(Request $request, ClinicUserService $people, string $id): JsonResponse
    {
        return response()->json($people->vetAccount($request->user()->clinicId(), $id));
    }

    /** An account, an invitation waiting, or neither [443][446] — all a colleague is told of it. */
    public function vetStanding(Request $request, ClinicUserService $people, string $id): JsonResponse
    {
        return response()->json(['standing' => $people->vetStanding($request->user()->clinicId(), $id)]);
    }

    /** Invite the vet at the address on their card — never one from the request. */
    public function inviteVet(Request $request, ClinicUserService $people, string $id): JsonResponse
    {
        $sent = $people->inviteVet($request->user(), $id);

        return response()->json([
            'message' => __('An invitation was sent to :email.', ['email' => $sent['email']]),
            ...$people->vetAccount($request->user()->clinicId(), $id),
        ]);
    }

    /** The person already signing in with the card's address signs in as this vet. */
    public function linkVet(Request $request, ClinicUserService $people, string $id): JsonResponse
    {
        $name = $people->linkVet($request->user(), $id);

        return response()->json([
            'message' => __(':name now signs in as this vet.', ['name' => $name]),
            ...$people->vetAccount($request->user()->clinicId(), $id),
        ]);
    }

    /** Take back the invitation waiting on the vet's address. */
    public function cancelVet(Request $request, ClinicUserService $people, string $id): JsonResponse
    {
        $people->cancelVet($request->user(), $id);

        return response()->json([
            'message' => __('The invitation was taken back.'),
            ...$people->vetAccount($request->user()->clinicId(), $id),
        ]);
    }

    /** What the link is for: which clinic is asking, and which address they asked. */
    public function show(ClinicUserService $people, string $token): JsonResponse
    {
        return response()->json($people->look($token));
    }

    /**
     * A name and a password: the account is made, in the clinic the token
     * named, and signed in straight away.
     *
     * The address is the invitation's own and is never taken from the
     * request — it is what the link was sent to, and the whole of what the
     * clinic vouched for. The password goes through the one policy every
     * password here is set by (App\Support\PasswordPolicy).
     */
    public function accept(Request $request, ClinicUserService $people, string $token): JsonResponse
    {
        $email = $people->look($token)['email'];
        // The name only steers the "not built out of your own details" rule, and it is
        // read before validation has run — so anything that isn't a string is nothing
        // here, rather than a cast that would warn its way into a 500 on a public route.
        $name = $request->input('name');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'password' => [...PasswordPolicy::rules($email, is_string($name) ? $name : ''), 'confirmed'],
        ]);

        return response()->json(['user' => $people->accept($request, $token, $data['name'], $data['password'])], 201);
    }
}
