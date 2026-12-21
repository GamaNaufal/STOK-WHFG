<?php

namespace App\Http\Controllers;

use App\Services\DeliveryAnnouncementService;
use App\Models\Box;
use App\Models\DeliveryOrder;
use App\Models\MasterLocation;
use App\Models\NotFullBoxRequest;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockWithdrawal;
use App\Services\AuditService;
use App\Services\LocationAssignmentService;
use App\Services\StockFreeze;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class StockWithdrawalController extends Controller
{
    private const DELIVERY_APPROVAL_PENDING_MESSAGE = 'Delivery diblokir: masih ada request box not full yang menunggu approval supervisi.';

    public function __construct(
        private readonly LocationAssignmentService $locationAssignmentService
    ) {}

    private function ensureWarehouseRole(): void
    {
        abort_unless(Auth::check() && Auth::user()->canAccess('delivery_pick'), 403);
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

    private function getStoredLocationPivotSubquery()
    {
        return DB::table('pallet_boxes as pb')
            ->join('pallets', 'pallets.id', '=', 'pb.pallet_id')
            ->join('stock_locations', 'stock_locations.pallet_id', '=', 'pallets.id')
            ->whereNull('pallets.deleted_at')
            ->where('stock_locations.warehouse_location', '!=', 'Unknown')
            ->select('pb.box_id', DB::raw('MAX(pb.id) as pivot_id'))
            ->groupBy('pb.box_id');
    }

    private function resolveStoredPalletForBox(int $boxId): ?Pallet
    {
        $query = Pallet::query()
            ->select('pallets.*')
            ->join('pallet_boxes', 'pallet_boxes.pallet_id', '=', 'pallets.id')
            ->join('stock_locations', 'stock_locations.pallet_id', '=', 'pallets.id')
            ->where('pallet_boxes.box_id', $boxId)
            ->where('stock_locations.warehouse_location', '!=', 'Unknown')
            ->orderByDesc('pallet_boxes.id')
            ->with('stockLocation');

        return $query->first();
    }

    private function hasPendingAdditionalNotFullRequestForOrder(int $orderId): bool
    {
        $query = NotFullBoxRequest::where('delivery_order_id', $orderId)
            ->where('status', 'pending');

        return $query->exists();
    }

    private function findInvalidMasterPartNumber(array $items): ?string
    {
        $partNumbers = collect($items)
            ->map(fn ($item) => trim((string) ($item['part_number'] ?? '')))
            ->filter()
            ->unique()
            ->values();

        if ($partNumbers->isEmpty()) {
            return null;
        }

        $partSettings = PartSetting::query()
            ->whereIn('part_number', $partNumbers->all())
            ->get()
            ->keyBy('part_number');

        foreach ($partNumbers as $partNumber) {
            $partSetting = $partSettings->get($partNumber);
            if (! $partSetting || (string) $partSetting->part_number !== $partNumber) {
                return $partNumber;
            }
        }

        return null;
    }

    /**
     * Show the fulfillment page for a delivery order
     */
    public function fulfillOrder($id)
    {
        $this->ensureWarehouseRole();

        $order = DeliveryOrder::with('items')->findOrFail($id);

        if ($this->hasPendingAdditionalNotFullRequestForOrder((int) $order->id)) {
            return redirect()->route('delivery.index')->with('error', self::DELIVERY_APPROVAL_PENDING_MESSAGE);
        }

        return view('operator.delivery.fulfill', compact('order'));
    }

    /**
     * Search for part numbers
     */
    public function searchParts(Request $request)
    {
        $this->ensureWarehouseRole();

        $query = $request->input('q', '');

        $boxPartsQuery = DB::table('boxes')
            ->whereNull('boxes.deleted_at')
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->where('boxes.part_number', 'like', '%'.$query.'%')
            ->select('boxes.part_number')
            ->distinct()
            ->limit(20);

        $boxParts = $this->applyStoredLocationExistsFilter($boxPartsQuery)
            ->pluck('boxes.part_number');

        $legacyParts = PalletItem::select('part_number')
            ->distinct()
            ->where('part_number', 'like', '%'.$query.'%')
            ->whereHas('pallet', function ($q) {
                $q->whereHas('stockLocation')
                    ->whereDoesntHave('boxes', fn ($boxQuery) => $boxQuery->withTrashed());
            })
            ->limit(20)
            ->pluck('part_number');

        $parts = $boxParts->merge($legacyParts)->unique()->values();

        if ($parts->isEmpty()) {
            return response()->json(['results' => []]);
        }

        $totals = $this->getTotalsByPartNumbers($parts->all());

        $results = [];
        foreach ($parts as $partNumber) {
            $totalQty = (int) ($totals[$partNumber] ?? 0);
            if ($totalQty > 0) {
                $results[] = [
                    'part_number' => $partNumber,
                    'total_stock' => $totalQty,
                ];
            }
        }

        return response()->json(['results' => $results]);
    }

    /**
     * Preview locations for withdrawal (FIFO order)
     */
    public function preview(Request $request)
    {
        $this->ensureWarehouseRole();

        $request->validate([
            'part_number' => 'required|string',
            'pcs_quantity' => 'required|integer|min:1',
            'delivery_order_id' => 'nullable|integer',
        ]);

        $partNumber = $request->input('part_number');
        $requestedQty = (int) $request->input('pcs_quantity');
        $orderId = $request->input('delivery_order_id');

        if (! $this->findExactPartSetting($partNumber)) {
            return response()->json([
                'success' => false,
                'message' => 'No Part tidak ditemukan di Master Part.',
            ], 422);
        }

        $reservedLocations = [];
        $reservedTotal = 0;

        if ($orderId) {
            $reservedBoxes = $this->getReservedBoxesForOrder((int) $orderId, $partNumber);
            foreach ($reservedBoxes as $box) {
                $pallet = $this->resolveStoredPalletForBox((int) $box->id);
                $stockLocation = $pallet?->stockLocation;
                $reservedLocations[] = [
                    'pallet_id' => $pallet?->id,
                    'pallet_number' => $pallet?->pallet_number ?? '-',
                    'warehouse_location' => $stockLocation?->warehouse_location ?? 'Unknown',
                    'stored_date' => $box->created_at ? Carbon::parse($box->created_at)->format('d/m/Y H:i') : '-',
                    'available_pcs' => (int) $box->pcs_quantity,
                    'available_box' => 1,
                    'pcs_per_box' => (int) $box->pcs_quantity,
                    'will_take_pcs' => (int) $box->pcs_quantity,
                    'will_take_box' => 1,
                    'box_number' => $box->box_number,
                    'order' => count($reservedLocations) + 1,
                    'is_not_full' => (bool) $box->is_not_full,
                    'is_reserved' => true,
                ];
                $reservedTotal += (int) $box->pcs_quantity;
            }
        }

        $remainingQty = max(0, $requestedQty - $reservedTotal);
        $plannedQty = $reservedTotal;

        if (! $orderId) {
            // Get total available stock (exclude reserved boxes)
            $totalStock = $this->getTotalStockForPart($partNumber, true);

            if ($totalStock < $requestedQty) {
                return response()->json([
                    'success' => false,
                    'message' => "Stok tidak cukup! Available: {$totalStock} PCS, Requested: {$requestedQty} PCS",
                    'available' => $totalStock,
                    'requested' => $requestedQty,
                ], 422);
            }

            $locations = $this->getLocationsByFIFO($partNumber, $requestedQty, true, true);
            $plannedQty = (int) collect($locations)->sum('will_take_pcs');
            if ($plannedQty < $requestedQty) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stok tersedia, namun kombinasi box tidak memenuhi kuantitas exact. Butuh box not full.',
                    'available' => $totalStock,
                    'requested' => $requestedQty,
                ], 422);
            }
        } else {
            // Only take from non-assigned boxes for the remaining qty.
            // Assigned boxes are already included in $reservedLocations.
            $locations = $remainingQty > 0
                ? $this->getLocationsByFIFO($partNumber, $remainingQty, true, true)
                : [];

            $plannedQty += (int) collect($locations)->sum('will_take_pcs');

            if ($remainingQty > 0 && $plannedQty < $requestedQty) {
                return response()->json([
                    'success' => true,
                    'part_number' => $partNumber,
                    'requested_qty' => $requestedQty,
                    'planned_qty' => $plannedQty,
                    'needs_not_full' => true,
                    'not_full_pcs_needed' => $requestedQty - $plannedQty,
                    'locations' => array_merge($reservedLocations, $locations),
                ]);
            }

            if ($remainingQty > 0 && $plannedQty <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stok tidak tersedia untuk pengiriman ini.',
                    'available' => 0,
                    'requested' => $requestedQty,
                ], 422);
            }
        }

        $locations = array_merge($reservedLocations, $locations);

        return response()->json([
            'success' => true,
            'part_number' => $partNumber,
            'requested_qty' => $requestedQty,
            'planned_qty' => $plannedQty,
            'total_available' => $orderId ? ($reservedTotal + $this->getTotalStockForPart($partNumber, true)) : $this->getTotalStockForPart($partNumber, true),
            'locations' => $locations,
        ]);
    }

    /**
     * Preview locations for multiple items from cart
     */
    public function previewCart(Request $request)
    {
        $request->validate([
            'items' => 'required|array',
            'items.*.part_number' => 'required|string',
            'items.*.pcs_quantity' => 'required|integer|min:1',
        ]);

        $items = $request->input('items');
        $invalidPart = $this->findInvalidMasterPartNumber($items);
        if ($invalidPart !== null) {
            return response()->json([
                'success' => false,
                'message' => "No Part {$invalidPart} tidak ditemukan di Master Part.",
            ], 422);
        }
        $previewData = [];
        $partNumbers = collect($items)->pluck('part_number')->filter()->values();
        $totals = $this->getTotalsByPartNumbers($partNumbers->all());

        try {
            foreach ($items as $cartItem) {
                $partNumber = $cartItem['part_number'];
                $requestedQty = $cartItem['pcs_quantity'];

                // Get total available stock
                $totalStock = (int) ($totals[$partNumber] ?? 0);

                if ($totalStock < $requestedQty) {
                    return response()->json([
                        'success' => false,
                        'message' => "Stok tidak cukup untuk part {$partNumber}! Available: {$totalStock} PCS, Requested: {$requestedQty} PCS",
                    ], 422);
                }

                // Get locations in FIFO order
                $locations = $this->getLocationsByFIFO($partNumber, $requestedQty, true, true);
                $plannedQty = (int) collect($locations)->sum('will_take_pcs');
                if ($plannedQty < $requestedQty) {
                    return response()->json([
                        'success' => false,
                        'message' => "Stok tersedia, namun kombinasi box part {$partNumber} tidak memenuhi kuantitas exact. Butuh box not full.",
                    ], 422);
                }

                $previewData[] = [
                    'part_number' => $partNumber,
                    'requested_qty' => $requestedQty,
                    'total_available' => $totalStock,
                    'locations' => $locations,
                ];
            }

            return response()->json([
                'success' => true,
                'preview' => $previewData,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Undo a withdrawal
     */
    public function undo($withdrawalId)
    {
        $this->ensureWarehouseRole();

        try {
            $result = StockFreeze::localTransaction(function () use ($withdrawalId) {
                $withdrawal = StockWithdrawal::whereKey($withdrawalId)->lockForUpdate()->firstOrFail();

                if ($withdrawal->status === 'reversed') {
                    return [
                        'success' => false,
                        'message' => 'Withdrawal ini sudah di-undo sebelumnya',
                        'status' => 422,
                    ];
                }

                $batchId = $withdrawal->withdrawal_batch_id;
                $batchWithdrawals = StockWithdrawal::where('withdrawal_batch_id', $batchId)
                    ->where('status', 'completed')
                    ->lockForUpdate()
                    ->get();

                $palletItemIds = $batchWithdrawals
                    ->pluck('pallet_item_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                $palletItemsById = $palletItemIds->isEmpty()
                    ? collect()
                    : PalletItem::whereIn('id', $palletItemIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                $boxIds = $batchWithdrawals
                    ->pluck('box_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                $boxesById = $boxIds->isEmpty()
                    ? collect()
                    : Box::whereIn('id', $boxIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                foreach ($batchWithdrawals as $batchWithdrawal) {
                    if (! $batchWithdrawal instanceof StockWithdrawal) {
                        continue;
                    }

                    $restoredPalletId = null;
                    $palletItem = null;

                    if ($batchWithdrawal->pallet_item_id) {
                        $palletItem = $palletItemsById->get((int) $batchWithdrawal->pallet_item_id);
                        if ($palletItem) {
                            $restoredPalletId = (int) $palletItem->pallet_id;
                        }
                    }

                    $box = null;
                    if ($batchWithdrawal->box_id) {
                        $box = $boxesById->get((int) $batchWithdrawal->box_id);
                        if (! $box) {
                            throw new \RuntimeException('Box withdrawal tidak ditemukan dan tidak dapat dipulihkan.');
                        }

                        if (! $restoredPalletId) {
                            $restoredPalletId = (int) DB::table('pallet_boxes')
                                ->where('box_id', $box->id)
                                ->orderByDesc('id')
                                ->value('pallet_id');
                        }
                    }

                    if (! $restoredPalletId) {
                        throw new \RuntimeException('Pallet asal withdrawal tidak ditemukan.');
                    }

                    $pallet = Pallet::withTrashed()
                        ->whereKey($restoredPalletId)
                        ->lockForUpdate()
                        ->first();
                    if (! $pallet) {
                        throw new \RuntimeException('Pallet asal withdrawal sudah tidak tersedia.');
                    }

                    if ($pallet->trashed()) {
                        $pallet->restore();
                    }

                    if ($box) {
                        $box->is_withdrawn = false;
                        $box->withdrawn_at = null;
                        $box->save();
                    }

                    if (! $palletItem) {
                        $palletItem = PalletItem::firstOrCreate(
                            [
                                'pallet_id' => $restoredPalletId,
                                'part_number' => $batchWithdrawal->part_number,
                            ],
                            [
                                'pcs_quantity' => 0,
                                'box_quantity' => 0,
                            ]
                        );
                        $palletItem = PalletItem::whereKey($palletItem->id)->lockForUpdate()->firstOrFail();
                    }

                    $palletItem->pcs_quantity = (int) $palletItem->pcs_quantity + (int) $batchWithdrawal->pcs_quantity;
                    $palletItem->box_quantity = (int) $palletItem->box_quantity + (int) $batchWithdrawal->box_quantity;
                    $palletItem->save();

                    if (! empty($batchWithdrawal->warehouse_location) && $batchWithdrawal->warehouse_location !== 'Unknown') {
                        $masterLocation = MasterLocation::where('code', $batchWithdrawal->warehouse_location)
                            ->lockForUpdate()
                            ->first();

                        if (! $masterLocation) {
                            throw new \RuntimeException('Master lokasi asal withdrawal tidak ditemukan.');
                        }

                        $this->locationAssignmentService->assign(
                            (int) $masterLocation->id,
                            Pallet::findOrFail($restoredPalletId),
                            $box?->created_at ?? now()
                        );
                    }

                    $batchWithdrawal->status = 'reversed';
                    $batchWithdrawal->save();
                }

                $original = \App\Models\AuditLog::where('type', 'stock_withdrawal')->where('model', 'StockWithdrawal')
                    ->where('model_id', $batchWithdrawals->min('id'))->where('action', 'completed')->first();
                $deliveryId = $original?->getNewValuesArray()['delivery_order_id'] ?? null;
                if ($deliveryId && ($order = DeliveryOrder::withTrashed()->find($deliveryId))) {
                    app(DeliveryAnnouncementService::class)->sync($order, reversed: $boxesById->pluck('box_number')->all());
                }

                AuditService::record('stock_withdrawal', 'reversed', 'StockWithdrawal', $withdrawal->id, Auth::id(),
                    ['status' => 'completed'], ['status' => 'reversed',
                        'withdrawal_batch_id' => (string) $batchId,
                        'pcs_quantity' => (int) $batchWithdrawals->sum('pcs_quantity'),
                        'box_quantity' => $batchWithdrawals->count()],
                    "Withdrawal batch {$batchId} dikembalikan.");

                return [
                    'success' => true,
                    'message' => 'Withdrawal berhasil di-undo',
                    'status' => 200,
                ];
            });

            return response()->json([
                'success' => (bool) ($result['success'] ?? false),
                'message' => $result['message'] ?? null,
            ], (int) ($result['status'] ?? 200));
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get total stock for a part number (exclude items with 0 quantity)
     */
    private function getTotalStockForPart($partNumber, bool $excludeAssigned = false)
    {
        $boxTotalQuery = Box::query()->forExactPart($partNumber)->toBase()
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->when($excludeAssigned, function ($q) {
                $q->whereNull('boxes.assigned_delivery_order_id');
            });

        $boxTotal = $this->applyStoredLocationExistsFilter($boxTotalQuery)
            ->sum('boxes.pcs_quantity');

        $legacyTotal = PalletItem::where('part_number', $partNumber)
            ->where('pcs_quantity', '>', 0)
            ->whereHas('pallet', function ($q) {
                $q->whereHas('stockLocation')
                    ->whereDoesntHave('boxes', fn ($boxQuery) => $boxQuery->withTrashed());
            })
            ->sum('pcs_quantity');

        return (int) $boxTotal + (int) $legacyTotal;
    }

    /**
     * Get total stock for multiple part numbers
     */
    private function getTotalsByPartNumbers(array $partNumbers): array
    {
        $partNumbers = array_values(array_unique(array_filter($partNumbers)));
        if (empty($partNumbers)) {
            return [];
        }

        $boxTotalsQuery = DB::table('boxes')
            ->whereNull('boxes.deleted_at')
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->whereIn('boxes.part_number', $partNumbers)
            ->groupBy('boxes.part_number')
            ->select('boxes.part_number', DB::raw('SUM(boxes.pcs_quantity) as total'));

        $boxTotals = $this->applyStoredLocationExistsFilter($boxTotalsQuery)
            ->pluck('total', 'boxes.part_number');

        $legacyTotals = PalletItem::select('part_number', DB::raw('SUM(pcs_quantity) as total'))
            ->whereIn('part_number', $partNumbers)
            ->where('pcs_quantity', '>', 0)
            ->whereHas('pallet', function ($q) {
                $q->whereHas('stockLocation')
                    ->whereDoesntHave('boxes', fn ($boxQuery) => $boxQuery->withTrashed());
            })
            ->groupBy('part_number')
            ->pluck('total', 'part_number');

        $totals = [];
        foreach ($partNumbers as $partNumber) {
            $totals[$partNumber] = (int) ($boxTotals[$partNumber] ?? 0) + (int) ($legacyTotals[$partNumber] ?? 0);
        }

        return $totals;
    }

    /**
     * Get warehouse locations in FIFO order
     */
    private function getLocationsByFIFO($partNumber, $requestedQty, bool $excludeAssigned = false, bool $strictRemaining = false)
    {
        $locations = [];
        $remainingQty = $requestedQty;

        $storedPivotSubquery = $this->getStoredLocationPivotSubquery();

        $boxRows = Box::query()->forExactPart($partNumber)->toBase()
            ->joinSub($storedPivotSubquery, 'stored_box', function ($join) {
                $join->on('stored_box.box_id', '=', 'boxes.id');
            })
            ->join('pallet_boxes as pb', 'pb.id', '=', 'stored_box.pivot_id')
            ->join('pallets', 'pallets.id', '=', 'pb.pallet_id')
            ->join('stock_locations', 'stock_locations.pallet_id', '=', 'pallets.id')
            ->whereNull('pallets.deleted_at')
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->whereNotIn('boxes.id', function ($q) {
                $q->select('box_id')
                    ->from('delivery_pick_items')
                    ->whereIn('pick_session_id', function ($q2) {
                        $q2->select('id')
                            ->from('delivery_pick_sessions')
                            ->whereIn('status', ['scanning', 'blocked', 'approved']);
                    });
            })
            ->when($excludeAssigned, function ($q) {
                $q->whereNull('boxes.assigned_delivery_order_id');
            })
            ->orderBy('boxes.created_at', 'asc')
            ->select([
                'boxes.id as box_id',
                'boxes.box_number',
                'boxes.pcs_quantity',
                'boxes.is_not_full',
                'boxes.created_at as stored_at',
                'pallets.id as pallet_id',
                'pallets.pallet_number',
                'stock_locations.warehouse_location',
            ])
            ->get();

        foreach ($boxRows as $box) {
            if ($remainingQty <= 0) {
                break;
            }

            if ($strictRemaining && (int) $box->pcs_quantity > $remainingQty) {
                continue;
            }

            $takeQty = min($remainingQty, (int) $box->pcs_quantity);

            $locations[] = [
                'pallet_id' => $box->pallet_id,
                'pallet_number' => $box->pallet_number,
                'warehouse_location' => $box->warehouse_location,
                'stored_date' => $box->stored_at ? Carbon::parse($box->stored_at)->format('d/m/Y H:i') : '-',
                'available_pcs' => (int) $box->pcs_quantity,
                'available_box' => 1,
                'pcs_per_box' => (int) $box->pcs_quantity,
                'will_take_pcs' => $takeQty,
                'will_take_box' => 1,
                'box_number' => $box->box_number,
                'order' => count($locations) + 1,
                'is_not_full' => (bool) $box->is_not_full,
                'is_reserved' => false,
            ];

            $remainingQty -= $takeQty;
        }

        if (count($locations) === 0) {
            $palletItems = PalletItem::where('part_number', $partNumber)
                ->where('pcs_quantity', '>', 0)
                ->whereHas('pallet', function ($q) {
                    $q->whereHas('stockLocation')
                        ->whereDoesntHave('boxes', fn ($boxQuery) => $boxQuery->withTrashed());
                })
                ->with(['pallet' => function ($q) {
                    $q->with('stockLocation');
                }])
                ->orderBy('created_at', 'asc')
                ->get();

            foreach ($palletItems as $item) {
                if ($remainingQty <= 0) {
                    break;
                }

                if ($item->pcs_quantity <= 0) {
                    continue;
                }

                $takeQty = min($remainingQty, $item->pcs_quantity);
                $stockLocation = $item->pallet->stockLocation;
                $pcsPerBox = $item->box_quantity > 0 ? $item->pcs_quantity / $item->box_quantity : 0;
                $boxesToTake = $pcsPerBox > 0 ? floor($takeQty / $pcsPerBox) : 0;

                $locations[] = [
                    'pallet_id' => $item->pallet->id,
                    'pallet_number' => $item->pallet->pallet_number,
                    'box_number' => '-',
                    'warehouse_location' => $stockLocation ? $stockLocation->warehouse_location : 'Unknown',
                    'stored_date' => $stockLocation ? $stockLocation->stored_at->format('d/m/Y H:i') : '-',
                    'available_pcs' => $item->pcs_quantity,
                    'available_box' => $item->box_quantity,
                    'pcs_per_box' => $pcsPerBox,
                    'will_take_pcs' => $takeQty,
                    'will_take_box' => $boxesToTake,
                    'order' => count($locations) + 1,
                ];

                $remainingQty -= $takeQty;
            }
        }

        return $locations;
    }

    private function getReservedBoxesForOrder(int $orderId, string $partNumber)
    {
        $query = Box::query()
            ->with(['pallets.stockLocation'])
            ->forExactPart($partNumber)
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->where('boxes.assigned_delivery_order_id', $orderId)
            ->whereNotIn('boxes.id', function ($q) {
                $q->select('box_id')
                    ->from('delivery_pick_items')
                    ->whereIn('pick_session_id', function ($q2) {
                        $q2->select('id')
                            ->from('delivery_pick_sessions')
                            ->whereIn('status', ['scanning', 'blocked', 'approved']);
                    });
            })
            ->orderBy('boxes.created_at', 'asc');

        return $this->applyStoredLocationExistsFilter($query)->get();
    }

    /**
     * Get withdrawal history
     */
    public function history()
    {
        $withdrawals = StockWithdrawal::with(['user', 'palletItem'])
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return view('operator.stock-withdrawal.history', [
            'withdrawals' => $withdrawals,
        ]);
    }
}
