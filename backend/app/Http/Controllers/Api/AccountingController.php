<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The books' two reports:
 *   GET /accounting/report?from=YYYY-MM-DD&to=YYYY-MM-DD — income and expenses
 *     over a period (this calendar year by default);
 *   GET /accounting/debtors — who owes the clinic money, aged as of today.
 *
 * Open to everyone in the clinic, not only the account holder: the person at
 * the desk taking a cash payment is usually not the holder, and these are the
 * clinic's own takings rather than VetPal's bill (which does sit behind
 * App\Http\Middleware\EnsureClinicOwner).
 *
 * The service is injected per action, as everywhere here. The query is only
 * defended against not being a string (?from[]=x); the dates themselves are
 * the service's business.
 */
class AccountingController extends Controller
{
    public function report(Request $request, AccountingService $accounting): JsonResponse
    {
        [$from, $to] = [$request->query('from'), $request->query('to')];

        return response()->json($accounting->report(is_string($from) ? $from : '', is_string($to) ? $to : ''));
    }

    public function debtors(AccountingService $accounting): JsonResponse
    {
        return response()->json($accounting->debtors());
    }
}
