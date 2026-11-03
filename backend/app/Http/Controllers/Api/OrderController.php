<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buying a package of SMS, more space, or a plan (App\Services\OrderService):
 *   POST   /user/sms             {sms}   pick a package; answers the token of the page it is paid at
 *   POST   /user/storage         {gb}    take on space; the same, and the same page
 *   POST   /user/plan            {plan}  move to another plan; the same again
 *   GET    /user/orders/{token}          what that page is for
 *   POST   /user/orders/{token}/pay      pay, which is what adds it to the account
 *   DELETE /user/orders/{token}          walk away from it
 *
 * Three start routes and one set of token routes, because a payment is a
 * payment: the page, the one-time address and the once-only claim are the
 * same whichever of the three is being bought.
 *
 * A controller of its own rather than more methods on
 * App\Http\Controllers\Api\ProfileController: that one is the signed-in user's
 * settings — their name, their password, how full the clinic's space is, how
 * many SMS it has left — while this is a purchase with a lifetime of its own,
 * the same reason OwnerEmailController and ClinicUserController are separate.
 * Reading the counters stays a setting and stays there.
 *
 * All six are the account holder's (App\Http\Middleware\EnsureClinicOwner):
 * a colleague does the clinic's work, never its money. None of them is
 * public, which is what makes this flow unlike a clinic's invitation — the
 * payer has an account, so the token never has to stand in for one.
 *
 * NO CARD DETAIL IS EVER ACCEPTED HERE. pay() takes the token in the address
 * and nothing else; the card boxes on the page exist to look like a gateway
 * and never leave the browser. There is no provider and nothing is charged.
 */
class OrderController extends Controller
{
    /**
     * Pick a package of SMS. Which packages exist, and whether the account
     * has room for one, is App\Services\OrderService's business — the raw
     * input goes straight there, as on every other route about money.
     *
     * No message: the app goes to the payment page at once and there is
     * nothing to say yet.
     */
    public function sms(Request $request, OrderService $orders): JsonResponse
    {
        return response()->json([
            'order' => $orders->startSms($request->user()->clinicRow(), $request->input('sms')),
        ]);
    }

    /**
     * Take on more space. What a clinic may set itself, and what the rest of
     * this period comes to, is the service's business as well.
     */
    public function space(Request $request, OrderService $orders): JsonResponse
    {
        return response()->json([
            'order' => $orders->startSpace($request->user()->clinicRow(), $request->input('gb')),
        ]);
    }

    /**
     * Move to another plan. The plan's name is all that is taken from the
     * request: which plans are sold, whether this clinic may move to that one
     * and what space has to come with it are the service's
     * (App\Services\PlanService), measured off the clinic's own files.
     */
    public function plan(Request $request, OrderService $orders): JsonResponse
    {
        return response()->json([
            'order' => $orders->startPlan($request->user()->clinicRow(), $request->input('plan')),
        ]);
    }

    /** What the payment page is for. The token is never echoed back. */
    public function show(Request $request, OrderService $orders, string $token): JsonResponse
    {
        return response()->json(['order' => $orders->look($request->user()->clinicRow(), $token)]);
    }

    /** Pay, which is the only thing in VetPal that adds what a clinic has bought. */
    public function pay(Request $request, OrderService $orders, string $token): JsonResponse
    {
        $paid = $orders->pay($request->user()->clinicRow(), $token);

        return response()->json(['message' => match ($paid['kind']) {
            'plan' => __('Your plan was changed.'),
            'space' => __('Your space was saved.'),
            default => __('Your SMS were added.'),
        }] + $paid);
    }

    /** Walk away from something that hasn't been paid for. */
    public function cancel(Request $request, OrderService $orders, string $token): JsonResponse
    {
        $orders->cancel($request->user()->clinicRow(), $token);

        return response()->json(['message' => __('The order was cancelled.')]);
    }
}
