<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ProductOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The clinic's side of an order from the portal
 * (App\Services\ProductOrderService):
 *
 *   GET  /product-orders/{id}            the order with its lines, for its card
 *   POST /product-orders/{id}/ready      set aside; the owner is told
 *   POST /product-orders/{id}/collected  handed over {method?}: stock and books move
 *   POST /product-orders/{id}/declined   no
 *
 * Reading and noting an order as a record is the generic API's work; the
 * state moves only here, each exactly once.
 *
 * Thin, and the service is injected per action — safe under Octane.
 */
class ProductOrderController extends Controller
{
    public function show(ProductOrderService $orders, string $id): JsonResponse
    {
        return response()->json(['data' => $orders->show($id)]);
    }

    public function ready(ProductOrderService $orders, string $id): JsonResponse
    {
        return response()->json([
            'message' => __('The owner has been told the order is ready.'),
            'data' => $orders->ready($id),
        ]);
    }

    public function collected(Request $request, ProductOrderService $orders, string $id): JsonResponse
    {
        $method = $request->input('method');

        return response()->json([
            'message' => __('The order has been handed over.'),
            'data' => $orders->collect($id, is_string($method) ? $method : null),
        ]);
    }

    public function declined(ProductOrderService $orders, string $id): JsonResponse
    {
        return response()->json([
            'message' => __('The order has been declined.'),
            'data' => $orders->decline($id),
        ]);
    }
}
