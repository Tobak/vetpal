<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Controller;
use App\Services\ScanRelayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A phone lent to a desktop as its scanner [455] (App\Services\ScanRelayService).
 *
 * The desktop, signed in:
 *   POST   /scan-pairings         a new pairing for this session: {id, token, expires_at}
 *   GET    /scan-pairings/{id}    the poll: {phone, codes[]} — codes handed over once
 *   DELETE /scan-pairings/{id}    stop
 *
 * The phone, signed in to nothing — the token is the whole of it:
 *   GET  /phone-scan/{token}         {clinic, claimed}
 *   POST /phone-scan/{token}/claim   {device}: this phone is the scanner
 *   POST /phone-scan/{token}         {device, code}: one code read
 *
 * The desktop's session id is the request's own and never the body's.
 * Thin, services injected per action (Octane-safe).
 */
class ScanRelayController extends Controller
{
    public function open(Request $request, ScanRelayService $relay): JsonResponse
    {
        // Support looking at an account lends nobody's desk a scanner.
        if ($request->session()->has('impersonator_id')) {
            throw new RecordException([__('You are viewing this account: no phone can be paired with it.')], 403);
        }

        return response()->json($relay->open($request->user(), $request->session()->getId()), 201);
    }

    public function poll(string $id, Request $request, ScanRelayService $relay): JsonResponse
    {
        return response()->json($relay->poll($request->user(), $request->session()->getId(), (int) $id));
    }

    public function close(string $id, Request $request, ScanRelayService $relay): Response
    {
        $relay->close($request->user(), $request->session()->getId(), (int) $id);

        return response()->noContent();
    }

    public function look(string $token, ScanRelayService $relay): JsonResponse
    {
        return response()->json($relay->look($token));
    }

    public function claim(string $token, ScanRelayService $relay): JsonResponse
    {
        return response()->json(['device' => $relay->claim($token)], 201);
    }

    public function push(string $token, Request $request, ScanRelayService $relay): Response
    {
        $relay->push($token, $request->input('device'), $request->input('code'));

        return response()->noContent(202);
    }
}
