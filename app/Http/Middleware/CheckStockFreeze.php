<?php

namespace App\Http\Middleware;

use App\Services\StockFreeze;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckStockFreeze
{
    public function handle(Request $request, Closure $next): Response
    {
        // Reject scans and stale forms before validation or changes to the
        // operator's draft. Inventory transactions repeat the check under lock.
        $scope = $this->mutationScope($request);
        if ($scope && ($session = StockFreeze::active($scope))) {
            $message = StockFreeze::message($session);
            // Stock Input posts FormData through fetch without an Accept header.
            if ($request->expectsJson() || $request->isJson() || $request->headers->has('X-CSRF-TOKEN')) {
                return response()->json(['success' => false, 'message' => $message,
                    'errors' => ['stock_opname' => [$message]]], 422);
            }

            return back()->with('error', $message);
        }

        return $next($request);
    }

    private function mutationScope(Request $request): ?string
    {
        if ($request->isMethodSafe() || $request->routeIs(
            '*.preview', '*-preview', '*.print', '*.legacy-print', 'export.fulfillment.revise',
            'export.delivery-plans.import-excel', 'export.receiving.check-box',
        )) {
            return null;
        }

        if ($request->routeIs(
            'export.stock.*', 'export.receiving.*', 'export.picking.*', 'export.expired-box.*',
            'export.move-pallet.*', 'export.merge.*', 'export.fulfillment.*', 'export.pallet-plans.*',
            'export.delivery-plans.*', 'export.customer-delivery.*', 'export.customer-exceptions.*',
            'box-not-full.export.*', 'delivery.pick.export-issue.*',
        )) {
            return 'export';
        }

        return $request->routeIs(
            'stock-input.*', 'stock-view.*', 'move-pallet.*', 'merge-pallet.*', 'expired-box.*',
            'delivery-assign.*', 'delivery.pick.*', 'delivery.destroy', 'box-not-full.*',
        ) ? 'domestic' : null;
    }
}
