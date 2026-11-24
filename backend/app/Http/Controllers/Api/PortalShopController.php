<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PortalAuthService;
use App\Services\PortalService;
use App\Services\ProductOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The owner's side of ordering from their clinic
 * (App\Services\ProductOrderService):
 *
 *   GET    /portal/shop                   what their clinics sell, and their orders
 *   POST   /portal/orders/{clinic}        order from that clinic {lines, message}
 *   DELETE /portal/orders/{clinic}/{id}   take it back, unanswered
 *
 * Who they are is worked out from the session on every request, never read
 * from the body; the clinic in the address is checked against it.
 */
class PortalShopController extends Controller
{
    public function shop(PortalAuthService $auth, PortalService $portal, ProductOrderService $orders): JsonResponse
    {
        return response()->json($orders->shop($portal->who($auth->current())));
    }

    public function order(Request $request, PortalAuthService $auth, PortalService $portal,
        ProductOrderService $orders, int $clinic): JsonResponse
    {
        $made = $orders->place($portal->who($auth->current()), $clinic, [
            'lines' => $request->input('lines'),
            'message' => $request->input('message'),
        ]);

        return response()->json([
            'message' => __('Your order has been sent. You pay for it when you collect it at the clinic.'),
            'data' => $made,
        ], 201);
    }

    public function withdraw(PortalAuthService $auth, PortalService $portal,
        ProductOrderService $orders, int $clinic, string $id): JsonResponse
    {
        $orders->withdraw($portal->who($auth->current()), $clinic, $id);

        return response()->json(['message' => __('Your order has been withdrawn.')]);
    }
}
