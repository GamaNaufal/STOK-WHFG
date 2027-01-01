<?php

namespace App\Http\Controllers;

use App\Models\Pallet;
use App\Models\StockLocation;
use App\Models\DeliveryOrder;
use App\Models\DeliveryIssue;
use App\Models\DeliveryPickSession;
use App\Models\RoleFeatureAccess;
use App\Services\OperationalDashboardService;
use App\Services\ExpiredBoxService;
use App\Services\FeatureAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    private function operational(Request $request, array $extra = [])
    {
        $includeDetails = $request->user()->canAccess('dashboard_details') && ($request->boolean('show_details')
            || $request->anyFilled(['audit_page', 'audit_type', 'audit_action', 'audit_user']));
        $data = array_merge(app(OperationalDashboardService::class)->build($request, includeDetails: $includeDetails), $extra);
        $response = $request->expectsJson()
            ? response()->json(['html' => view('shared.partials.operational-dashboard-content', $data)->render(),
                'title' => 'Dashboard Analitik - Warehouse FG', 'url' => $request->fullUrl()])
            : response()->view('shared.operational-dashboard', $data);
        return $response->header('Cache-Control', 'private, no-store')->header('Vary', 'Accept');
    }

    public function details(Request $request, OperationalDashboardService $service)
    {
        $data = $service->buildDetails($request);
        $data['auditLogs']->withPath(route('dashboard'));

        return response()->json([
            'html' => view('shared.partials.operational-dashboard-details', $data)->render(),
            'updatedAt' => now()->format('d/m/Y H:i'),
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    private function applyStoredLocationExistsFilter($query)
    {
        return $query->whereExists(function ($sub) {
            $sub->select(DB::raw(1))
                ->from('pallet_boxes')
                ->join('pallets', 'pallets.id', '=', 'pallet_boxes.pallet_id')
                ->join('stock_locations', 'stock_locations.pallet_id', '=', 'pallets.id')
                ->whereColumn('pallet_boxes.box_id', 'boxes.id')
                ->whereNull('pallets.deleted_at')
                ->where('stock_locations.warehouse_location', '!=', 'Unknown');
        });
    }

    private function buildStockSummaryTotals(): array
    {
        // 1. Boxes
        $boxQuery = DB::table('boxes')
            ->where('boxes.is_withdrawn', false)
            ->whereNull('boxes.deleted_at')
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            });

        $boxQuery = $this->applyStoredLocationExistsFilter($boxQuery);

        $boxes = $boxQuery->groupBy('boxes.part_number')->groupByRaw('HEX(boxes.part_number)')
            ->select('boxes.part_number')->selectRaw('SUM(boxes.pcs_quantity) AS pcs')->get();

        // 2. Legacy Pallet Items
        $legacyItemsQuery = DB::table('pallet_items')
            ->join('pallets', 'pallets.id', '=', 'pallet_items.pallet_id')
            ->join('stock_locations', 'stock_locations.pallet_id', '=', 'pallets.id')
            ->whereNull('pallets.deleted_at')
            ->where('stock_locations.warehouse_location', '!=', 'Unknown')
            ->where('pallet_items.pcs_quantity', '>', 0)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('pallet_boxes')
                    ->whereColumn('pallet_boxes.pallet_id', 'pallets.id');
            });

        $legacy = $legacyItemsQuery->groupBy('pallet_items.part_number')->groupByRaw('HEX(pallet_items.part_number)')
            ->select('pallet_items.part_number')->selectRaw('SUM(pallet_items.pcs_quantity) AS pcs')->get();
        $totalItems = $boxes->pluck('part_number')->merge($legacy->pluck('part_number'))->filter()->unique()->count();

        // 3. Pallets with Location that contain stock
        $palletsWithLocation = DB::table('stock_locations')
            ->join('pallets', 'pallets.id', '=', 'stock_locations.pallet_id')
            ->whereNull('pallets.deleted_at')
            ->where('warehouse_location', '!=', 'Unknown')
            ->where(function ($q) {
                $q->whereExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('pallet_boxes')
                        ->join('boxes', 'boxes.id', '=', 'pallet_boxes.box_id')
                        ->whereColumn('pallet_boxes.pallet_id', 'stock_locations.pallet_id')
                        ->where('boxes.is_withdrawn', false)
                        ->whereNull('boxes.deleted_at')
                        ->where(function ($q2) {
                            \App\Models\Box::applyUsableExpiryFilter($q2, 'boxes');
                        });
                })->orWhereExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('pallet_items')
                        ->whereColumn('pallet_items.pallet_id', 'stock_locations.pallet_id')
                        ->where('pallet_items.pcs_quantity', '>', 0)
                        ->whereNotExists(function ($sub2) {
                            $sub2->select(DB::raw(1))
                                ->from('pallet_boxes')
                                ->whereColumn('pallet_boxes.pallet_id', 'stock_locations.pallet_id');
                        });
                });
            })
            ->count();

        return [
            'pallets_with_location' => $palletsWithLocation,
            'total_items' => $totalItems,
            'total_pcs' => (int) $boxes->sum('pcs') + (int) $legacy->sum('pcs'),
        ];
    }

    public function index(Request $request, FeatureAccessService $access)
    {
        $userRole = $request->user()->role;
        $analytics = $access->dashboardMode($userRole) === RoleFeatureAccess::DASHBOARD_ANALYTICS;
        if ($analytics) {
            if ($userRole === 'admin' && ! $request->expectsJson()) {
                app(ExpiredBoxService::class)->syncForDashboard();
            }
            return $this->operational($request, compact('userRole'));
        }
        if ($userRole === 'export_operator') {
            return response()->view('export.dashboard')->header('Cache-Control', 'private, no-store');
        }

        if ($userRole === 'admin_warehouse') app(ExpiredBoxService::class)->syncForDashboard();
        $stats = app(\App\Services\ReadCache::class)->remember('dashboard', 'role:'.$userRole.':'.today()->toDateString(),
            fn () => $this->roleStats($userRole), lock: true);

        return response()->view('shared.dashboard', compact('stats', 'userRole'))->header('Cache-Control', 'private, no-store');
    }

    private function roleStats(string $userRole): array
    {
        $stats = [];
        $stockSummaryTotals = $userRole === 'sales' ? [] : $this->buildStockSummaryTotals();
        $today = today();
        $tomorrow = $today->copy()->addDay();

        // WAREHOUSE OPERATOR
        if ($userRole === 'warehouse_operator') {
            $stats = [
                'role_label' => 'Warehouse Operator',
                'total_pallets' => Pallet::count(),
                'pallets_with_location' => $stockSummaryTotals['pallets_with_location'],
                'pallets_without_location' => Pallet::doesntHave('stockLocation')->count(),
                'total_locations' => StockLocation::distinct('warehouse_location')->count(),
                'total_items' => $stockSummaryTotals['total_items'],
                'total_pcs' => $stockSummaryTotals['total_pcs'],
                'pending_deliveries' => DeliveryPickSession::whereIn('status', ['scanning', 'blocked'])->count(),
            ];
        }
        // SALES
        elseif ($userRole === 'sales') {
            $stats = [
                'role_label' => 'Sales',
                'total_orders' => DeliveryOrder::count(),
                'pending_orders' => DeliveryOrder::where('status', 'pending')->count(),
                'approved_orders' => DeliveryOrder::where('status', 'approved')->count(),
                'completed_orders' => DeliveryOrder::where('status', 'completed')->count(),
                'today_orders' => DeliveryOrder::where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)->count(),
            ];
        }
        // PPC
        elseif ($userRole === 'ppc') {
            $stats = [
                'role_label' => 'PPC (Planning & Control)',
                'pending_approval' => DeliveryOrder::where('status', 'pending')->count(),
                'approved_orders' => DeliveryOrder::where('status', 'approved')->count(),
                'total_orders' => DeliveryOrder::count(),
                'total_stok_pcs' => $stockSummaryTotals['total_pcs'],
                'total_stok_items' => $stockSummaryTotals['total_items'],
            ];
        }
        elseif ($userRole === 'supervisi') {
            $stats = [
                'role_label' => 'Supervisi',
                'total_pallets' => Pallet::count(),
                'total_pcs' => $stockSummaryTotals['total_pcs'],
                'total_locations' => StockLocation::distinct('warehouse_location')->count(),
                'total_orders' => DeliveryOrder::count(),
                'completed_orders_today' => DeliveryOrder::where('status', 'completed')->where('created_at', '>=', $today)
                    ->where('created_at', '<', $tomorrow)->count(),
                'total_deliveries' => DeliveryPickSession::count(),
            ];
        }
        // ADMIN WAREHOUSE
        elseif ($userRole === 'admin_warehouse') {
            // Get expired box information
            $expiredService = app(ExpiredBoxService::class);
            $expiryCounts = $expiredService->getExpirableBoxesQuery()
                ->whereIn('boxes.expired_status', ['warning', 'expired'])->groupBy('boxes.expired_status')
                ->select('boxes.expired_status')->selectRaw('COUNT(*) AS box_count')->pluck('box_count', 'expired_status');

            $stats = [
                'role_label' => 'Admin Warehouse',
                'total_locations' => StockLocation::distinct('warehouse_location')->count(),
                'total_pallets' => Pallet::count(),
                'pallets_with_location' => $stockSummaryTotals['pallets_with_location'],
                'total_pcs' => $stockSummaryTotals['total_pcs'],
                'pending_scan_issues' => DeliveryIssue::where('status', 'pending')->count() + \App\Models\ExportPickingIssue::where('status', 'pending')->count(),
                'total_items' => $stockSummaryTotals['total_items'],
                'warning_boxes' => (int) ($expiryCounts['warning'] ?? 0),
                'expired_boxes' => (int) ($expiryCounts['expired'] ?? 0),
            ];
        }

        return $stats;
    }
}
