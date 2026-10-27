<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;

/**
 * GET /status — what the app needs before it knows who is looking: whether the
 * site is in maintenance. No login, so the maintenance page can be shown to a
 * visitor who never gets as far as signing in.
 */
class StatusController extends Controller
{
    public function __invoke(SettingService $settings): JsonResponse
    {
        return response()->json(['maintenance' => $settings->maintenance()]);
    }
}
