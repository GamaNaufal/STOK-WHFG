<?php

namespace App\Http\Controllers;

use App\Services\DeliveryAnnouncementService;
use App\Models\Box;
use App\Models\DeliveryIssue;
use App\Models\DeliveryOrder;
use App\Models\DeliveryPickItem;
use App\Models\DeliveryPickSession;
use App\Models\MasterLocation;
use App\Models\NotFullBoxRequest;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockLocation;
use App\Models\StockWithdrawal;
use App\Services\AuditService;
use App\Services\LocationAssignmentService;
use App\Services\PalletNumberService;
use App\Services\PickingVerificationActivityService;
use App\Services\StockFreeze;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeliveryPickController extends Controller
{
    private const DELIVERY_APPROVAL_PENDING_MESSAGE = 'Delivery diblokir: masih ada request box not full yang menunggu approval supervisi.';

    private const SESSION_RECALC_MESSAGE = 'Sesi picking ini perlu dihitung ulang karena ada order dengan prioritas tanggal lebih awal.';

    private const PICKABLE_ORDER_STATUSES = ['approved', 'processing', 'partial'];

    private const ACTIVE_LOCK_STATUSES = DeliveryPickSession::ACTIVE_LOCK_STATUSES;

    public function __construct(
        private readonly LocationAssignmentService $locationAssignmentService,
        private readonly PalletNumberService $palletNumberService,
        private readonly PickingVerificationActivityService $verificationActivityService
    ) {}

    private function unavailableBoxScanMessage(Box $box, bool $finalScan): string
    {
        if ($box->is_withdrawn) {
            return $finalScan
                ? 'Box sudah withdrawn. Sesi diblokir, tunggu penanganan issue oleh admin.'
                : 'Box sudah withdrawn dan tidak dapat diverifikasi. Gunakan box lain di picklist, sesi tetap aktif.';
        }

        if ($box->reactivated_until && $box->reactivated_until->lte(now())) {
            return $finalScan
                ? 'Masa aktif hasil packing box ini sudah habis. Box tidak dapat dikirim, sesi diblokir. Hubungi Admin Warehouse/Admin untuk menangani issue dan penggantian box.'
                : 'Masa aktif hasil packing box ini sudah habis. Box tidak dapat dipakai untuk delivery dan scan tidak dihitung. Gunakan box lain di picklist, sesi tetap aktif. Laporkan box ini ke Supervisi/Admin.';
        }

        return $finalScan
            ? 'Box expired tidak dapat dikirim. Sesi diblokir, hubungi Admin Warehouse/Admin untuk menangani issue.'
            : 'Box expired tidak dapat dipakai untuk delivery dan scan tidak dihitung. Gunakan box lain di picklist, sesi tetap aktif.';
    }

    private function authorizePickSessionView(DeliveryPickSession $session): void
    {
        $user = Auth::user();
        abort_unless(
            $user && $user->canAccess('delivery_pick'),
            403
        );

        if (! in_array($user->role, ['admin', 'admin_warehouse'], true)) {
            abort_unless((int) $session->created_by === (int) $user->id, 403);
        }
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

    private function resolveStoredPalletForBox(int $boxId, bool $lockRows = false): ?Pallet
    {
        $query = Pallet::query()
            ->select('pallets.*')
            ->join('pallet_boxes', 'pallet_boxes.pallet_id', '=', 'pallets.id')
            ->join('stock_locations', 'stock_locations.pallet_id', '=', 'pallets.id')
            ->where('pallet_boxes.box_id', $boxId)
            ->where('stock_locations.warehouse_location', '!=', 'Unknown')
            ->orderByDesc('pallet_boxes.id')
            ->with('stockLocation');

        if ($lockRows) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function syncLinkedPalletsAfterBoxDeactivation(Box $box): void
    {
        $linkedPallets = $box->pallets()
            ->with('stockLocation')
            ->lockForUpdate()
            ->get();

        foreach ($linkedPallets as $linkedPallet) {
            $activeForPart = $linkedPallet->activeBoxes()
                ->where('boxes.part_number', $box->part_number)
                ->get(['boxes.id', 'boxes.pcs_quantity']);

            $item = PalletItem::where('pallet_id', $linkedPallet->id)
                ->where('part_number', $box->part_number)
                ->lockForUpdate()
                ->first();

            if ($item) {
                $item->box_quantity = $activeForPart->count();
                $item->pcs_quantity = (int) $activeForPart->sum('pcs_quantity');
                $item->save();
            }

            $masterLocation = MasterLocation::where('current_pallet_id', $linkedPallet->id)
                ->lockForUpdate()
                ->first();
            if ($masterLocation) {
                $masterLocation->autoVacateIfEmpty();
            }

            if (! $linkedPallet->hasStoredInventory() && $linkedPallet->stockLocation) {
                $linkedPallet->stockLocation->delete();
            }
        }
    }

    private function getVerificationActiveLockedBoxIds(): array
    {
        return DB::table('delivery_pick_items')
            ->join('delivery_pick_sessions', 'delivery_pick_sessions.id', '=', 'delivery_pick_items.pick_session_id')
            ->whereIn('delivery_pick_sessions.status', self::ACTIVE_LOCK_STATUSES)
            ->pluck('delivery_pick_items.box_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function buildVerificationActiveLockedPoolsByOrderPart(): array
    {
        $rows = DB::table('delivery_pick_items')
            ->join('delivery_pick_sessions', 'delivery_pick_sessions.id', '=', 'delivery_pick_items.pick_session_id')
            ->join('boxes', 'boxes.id', '=', 'delivery_pick_items.box_id')
            ->whereIn('delivery_pick_sessions.status', self::ACTIVE_LOCK_STATUSES)
            ->select(
                'delivery_pick_sessions.delivery_order_id',
                'delivery_pick_items.part_number',
                'delivery_pick_items.pcs_quantity',
                'boxes.is_not_full'
            )
            ->orderBy('delivery_pick_items.id', 'asc')
            ->get();

        $pools = [];
        foreach ($rows as $row) {
            $orderId = (int) $row->delivery_order_id;
            $partNumber = (string) $row->part_number;
            $pools[$orderId][$partNumber][] = [
                'qty' => (int) $row->pcs_quantity,
                'is_not_full' => (bool) $row->is_not_full,
            ];
        }

        return $pools;
    }

    private function hasPendingAdditionalNotFullRequestForOrder(int $orderId, bool $lockRows = false): bool
    {
        $query = NotFullBoxRequest::where('delivery_order_id', $orderId)
            ->where('status', 'pending');

        if ($lockRows) {
            $query->lockForUpdate();
        }

        return $query->exists();
    }

    private function assertOrderDeliveryGateOpenOrFail(int $orderId, bool $lockRows = false): void
    {
        if ($this->hasPendingAdditionalNotFullRequestForOrder($orderId, $lockRows)) {
            throw new \RuntimeException(self::DELIVERY_APPROVAL_PENDING_MESSAGE);
        }
    }

    private function buildVerificationFifoPoolsByPart(): array
    {
        $lockedBoxIds = $this->getVerificationActiveLockedBoxIds();

        $rowsQuery = DB::table('boxes')
            ->whereNull('boxes.deleted_at')
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->whereNull('boxes.assigned_delivery_order_id')
            ->when(! empty($lockedBoxIds), function ($q) use ($lockedBoxIds) {
                $q->whereNotIn('boxes.id', $lockedBoxIds);
            })
            ->orderBy('boxes.created_at', 'asc')
            ->select('boxes.part_number', 'boxes.pcs_quantity', 'boxes.is_not_full');

        $rows = $this->applyStoredLocationExistsFilter($rowsQuery)->get();

        $pools = [];
        foreach ($rows as $row) {
            $pools[$row->part_number][] = [
                'qty' => (int) $row->pcs_quantity,
                'is_not_full' => (bool) $row->is_not_full,
            ];
        }

        return $pools;
    }

    private function buildVerificationReservedPoolsByOrderPart(): array
    {
        $rowsQuery = DB::table('boxes')
            ->whereNull('boxes.deleted_at')
            ->where('boxes.is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, 'boxes');
            })
            ->whereNotNull('boxes.assigned_delivery_order_id')
            ->orderBy('boxes.created_at', 'asc')
            ->select('boxes.assigned_delivery_order_id', 'boxes.part_number', 'boxes.pcs_quantity', 'boxes.is_not_full');

        $rows = $this->applyStoredLocationExistsFilter($rowsQuery)->get();

        $pools = [];
        foreach ($rows as $row) {
            $orderId = (int) $row->assigned_delivery_order_id;
            $partNumber = (string) $row->part_number;
            $pools[$orderId][$partNumber][] = [
                'qty' => (int) $row->pcs_quantity,
                'is_not_full' => (bool) $row->is_not_full,
            ];
        }

        return $pools;
    }

    public function verificationIndex()
    {
        $this->verificationActivityService->expireDue();
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return redirect()->route('delivery.index')->with('error', 'Unauthorized.');
        }

        $orders = DeliveryOrder::with('items')
            ->whereIn('status', self::PICKABLE_ORDER_STATUSES)
            ->orderBy('delivery_date', 'asc')
            ->limit(100)
            ->get();

        $currentUserId = (int) Auth::id();
        $globalActiveSession = DeliveryPickSession::with('creator')
            ->whereIn('status', self::ACTIVE_LOCK_STATUSES)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $fifoPools = $this->buildVerificationFifoPoolsByPart();
        $reservedPools = $this->buildVerificationReservedPoolsByOrderPart();
        $lockedPools = $this->buildVerificationActiveLockedPoolsByOrderPart();
        $partSettings = PartSetting::pluck('qty_box', 'part_number');

        $orders->each(function ($order) use (&$fifoPools, $reservedPools, $lockedPools, $partSettings, $globalActiveSession, $currentUserId) {
            $totalBoxesToPick = 0;
            $isReadyToPick = true;
            $hasPendingAdditionalApproval = $this->hasPendingAdditionalNotFullRequestForOrder((int) $order->id);

            $hasGlobalLock = $globalActiveSession !== null;
            $isActiveOrder = $hasGlobalLock && (int) $globalActiveSession->delivery_order_id === (int) $order->id;
            $isOwner = $isActiveOrder && (int) $globalActiveSession->created_by === $currentUserId;
            $ownerName = $hasGlobalLock ? trim((string) optional($globalActiveSession->creator)->name) : '';

            foreach ($order->items as $item) {
                $requiredQty = max(0, (int) $item->quantity - (int) $item->fulfilled_quantity);
                if ($requiredQty <= 0) {
                    continue;
                }

                $partNumber = (string) $item->part_number;
                $reservedPool = $reservedPools[$order->id][$partNumber] ?? [];
                $lockedPool = $lockedPools[$order->id][$partNumber] ?? [];
                $pool = $fifoPools[$partNumber] ?? [];

                $qtyPerBox = (int) ($partSettings[$partNumber] ?? 0);
                if ($qtyPerBox > 0) {
                    $fullBoxNeeded = intdiv($requiredQty, $qtyPerBox);
                    $needsNotFull = ($requiredQty % $qtyPerBox) > 0;
                    $totalBoxesToPick += $fullBoxNeeded + ($needsNotFull ? 1 : 0);

                    $fullAvailable = 0;
                    $hasNotFull = false;

                    foreach (array_merge($reservedPool, $lockedPool) as $entry) {
                        $entryQty = (int) ($entry['qty'] ?? 0);
                        $entryIsNotFull = (bool) ($entry['is_not_full'] ?? false) || $entryQty < $qtyPerBox;

                        if ($entryIsNotFull) {
                            $hasNotFull = true;
                        } elseif ($entryQty === $qtyPerBox) {
                            $fullAvailable++;
                        }
                    }

                    $fullMissing = max(0, $fullBoxNeeded - $fullAvailable);
                    $poolIndex = 0;
                    while (($fullMissing > 0 || ($needsNotFull && ! $hasNotFull)) && isset($pool[$poolIndex])) {
                        $entry = $pool[$poolIndex];
                        $entryQty = (int) ($entry['qty'] ?? 0);
                        $entryIsNotFull = (bool) ($entry['is_not_full'] ?? false) || $entryQty < $qtyPerBox;

                        if ($fullMissing > 0 && ! $entryIsNotFull && $entryQty === $qtyPerBox) {
                            $fullMissing--;
                            array_splice($pool, $poolIndex, 1);

                            continue;
                        }

                        if ($needsNotFull && ! $hasNotFull && $entryIsNotFull) {
                            $hasNotFull = true;
                            array_splice($pool, $poolIndex, 1);

                            continue;
                        }

                        $poolIndex++;
                    }

                    if ($fullMissing > 0 || ($needsNotFull && ! $hasNotFull)) {
                        $isReadyToPick = false;
                    }

                    $fifoPools[$partNumber] = $pool;

                    continue;
                }

                $reservedForOrder = 0;
                foreach (array_merge($reservedPool, $lockedPool) as $box) {
                    $reservedForOrder += (int) ($box['qty'] ?? 0);
                }

                $remainingNeeded = max(0, $requiredQty - $reservedForOrder);
                $takenFromFifo = 0;
                $selectedFifoBoxes = 0;

                $poolIndex = 0;
                while ($remainingNeeded > 0 && isset($pool[$poolIndex])) {
                    $box = $pool[$poolIndex];
                    $nextBoxQty = (int) ($box['qty'] ?? 0);
                    $isNotFull = (bool) ($box['is_not_full'] ?? false);

                    if ($nextBoxQty <= $remainingNeeded || $isNotFull) {
                        $takenFromFifo += $nextBoxQty;
                        $remainingNeeded -= $nextBoxQty;
                        $selectedFifoBoxes++;
                        array_splice($pool, $poolIndex, 1);
                    } else {
                        $poolIndex++;
                    }
                }

                $fifoPools[$partNumber] = $pool;

                $strictFulfillable = min($requiredQty, $reservedForOrder + $takenFromFifo);
                if ($strictFulfillable < $requiredQty) {
                    $isReadyToPick = false;
                }

                $totalBoxesToPick += count($reservedPool) + count($lockedPool) + $selectedFifoBoxes;
            }

            $order->total_box_to_pick = $totalBoxesToPick;
            $order->has_pending_additional_approval = $hasPendingAdditionalApproval;

            if ($hasPendingAdditionalApproval) {
                $order->is_ready_to_pick = false;
                $order->readiness_reason = 'Pending approval box not full';
            } elseif ($hasGlobalLock && ! $isOwner) {
                $order->is_ready_to_pick = false;
                $order->readiness_reason = null;
            } else {
                $order->is_ready_to_pick = $isReadyToPick || $isOwner;
                $order->readiness_reason = null;
            }

            $order->has_active_pick_session = $isActiveOrder;
            $order->active_pick_owned_by_current_user = $isOwner;
        });

        return view('operator.delivery.picking-verification', compact('orders'));
    }

    private function createSessionItems(DeliveryOrder $order, DeliveryPickSession $session): void
    {
        foreach ($order->items as $item) {
            $remainingQty = max(0, (int) $item->quantity - (int) $item->fulfilled_quantity);
            if ($remainingQty <= 0) {
                continue;
            }

            $remainingToSelect = $remainingQty;
            $reservedBoxes = $this->getReservedBoxesForOrder($order->id, $item->part_number, $order->delivery_date, true);
            $selectedReservedBoxes = collect();

            foreach ($reservedBoxes as $box) {
                if ((int) $box->pcs_quantity > $remainingToSelect) {
                    continue;
                }

                $selectedReservedBoxes->push($box);
                $remainingToSelect -= (int) $box->pcs_quantity;
            }

            foreach ($selectedReservedBoxes as $box) {
                DeliveryPickItem::firstOrCreate(
                    [
                        'pick_session_id' => $session->id,
                        'box_id' => $box->id,
                    ],
                    [
                        'part_number' => $box->part_number,
                        'pcs_quantity' => (int) $box->pcs_quantity,
                        'status' => 'pending',
                    ]
                );
            }

            $boxes = $this->getBoxesByFIFO($item->part_number, $remainingToSelect, $order->delivery_date, true);
            $totalPcs = (int) $selectedReservedBoxes->sum('pcs_quantity') + (int) $boxes->sum('pcs_quantity');

            if ($totalPcs <= 0) {
                throw new \RuntimeException('Stok box tidak cukup untuk part '.$item->part_number);
            }

            if ($totalPcs !== $remainingQty) {
                throw new \RuntimeException('Stok box tidak cukup untuk part '.$item->part_number);
            }

            foreach ($boxes as $box) {
                DeliveryPickItem::firstOrCreate(
                    [
                        'pick_session_id' => $session->id,
                        'box_id' => $box->id,
                    ],
                    [
                        'part_number' => $box->part_number,
                        'pcs_quantity' => (int) $box->pcs_quantity,
                        'status' => 'pending',
                    ]
                );
            }
        }
    }

    private function startOrReusePickSession(DeliveryOrder $order, int $userId, bool $verification = false): DeliveryPickSession
    {
        $this->verificationActivityService->expireDue();

        return DB::transaction(function () use ($order, $userId, $verification) {
            StockFreeze::assertWritable('domestic', exclusive: true);

            $lockedOrder = DeliveryOrder::with('items')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array((string) $lockedOrder->status, self::PICKABLE_ORDER_STATUSES, true)) {
                throw new \RuntimeException('Delivery ini tidak dapat memulai picking pada status saat ini.');
            }

            $this->assertOrderDeliveryGateOpenOrFail((int) $lockedOrder->id, true);

            $activeSession = DeliveryPickSession::with('creator')
                ->whereIn('status', self::ACTIVE_LOCK_STATUSES)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($activeSession) {
                $activeOrderId = (int) $activeSession->delivery_order_id;
                $isOwner = (int) $activeSession->created_by === $userId;

                if ($activeOrderId === (int) $lockedOrder->id) {
                    if (! $isOwner) {
                        $ownerName = trim((string) optional($activeSession->creator)->name);
                        throw new \RuntimeException('Order ini sedang diproses oleh '.($ownerName !== '' ? $ownerName : 'operator lain').'.');
                    }

                    if ($verification && ! $activeSession->verification_last_activity_at && ! $activeSession->items()->where('status', 'scanned')->exists()) {
                        $activeSession->verification_last_activity_at = now();
                        $activeSession->save();
                    }

                    return $activeSession;
                }

                if ($isOwner) {
                    throw new \RuntimeException('Anda masih memiliki proses delivery aktif di order #'.$activeOrderId.'. Lanjutkan atau batalkan dulu.');
                }

                $ownerName = trim((string) optional($activeSession->creator)->name);
                throw new \RuntimeException('Delivery sedang diproses oleh '.($ownerName !== '' ? $ownerName : 'operator lain').'.');
            }

            $pendingSessions = DeliveryPickSession::where('delivery_order_id', (int) $lockedOrder->id)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            /** @var DeliveryPickSession|null $session */
            $session = $pendingSessions->first();

            foreach ($pendingSessions as $pendingSession) {
                DeliveryPickItem::where('pick_session_id', (int) $pendingSession->id)
                    ->lockForUpdate()
                    ->delete();

                if ($session && (int) $pendingSession->id !== (int) $session->id) {
                    $pendingSession->status = 'cancelled';
                    $pendingSession->approval_notes = 'Sesi pending duplikat dibatalkan otomatis saat picking dimulai.';
                    $pendingSession->save();
                    AuditService::record('delivery_pick', 'cancelled', 'DeliveryPickSession', $pendingSession->id, null,
                        ['status' => 'pending'], ['status' => 'cancelled', 'delivery_order_id' => $lockedOrder->id],
                        "Sesi picking #{$pendingSession->id} dibatalkan otomatis karena duplikat.");
                }
            }

            if ($session) {
                $session->created_by = $userId;
                $session->status = 'scanning';
                $session->started_at = now();
                $session->completed_at = null;
                $session->approved_by = null;
                $session->approved_at = null;
                $session->verification_box_ids = null;
                $session->completion_status = 'pending';
                $session->redo_until = null;
                $session->save();
            } else {
                $session = DeliveryPickSession::create([
                    'delivery_order_id' => $lockedOrder->id,
                    'created_by' => $userId,
                    'status' => 'scanning',
                    'started_at' => now(),
                ]);
            }

            $session->verification_last_activity_at = $verification ? now() : null;
            $session->save();
            $this->createSessionItems($lockedOrder, $session);

            if (! $session->items()->exists()) {
                throw new \RuntimeException('Stok tidak cukup atau tidak ada rekomendasi FIFO yang tersedia.');
            }

            app(DeliveryAnnouncementService::class)->sync($lockedOrder);
            AuditService::record('delivery_pick', 'started', 'DeliveryPickSession', $session->id, $userId,
                [], ['status' => 'scanning', 'delivery_order_id' => $lockedOrder->id,
                    'verification' => $verification, 'box_count' => $session->items()->count()],
                "Sesi picking #{$session->id} dimulai untuk DO #{$lockedOrder->id}.");

            return $session;
        });
    }

    public function startPick($orderId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $order = DeliveryOrder::with('items')->findOrFail($orderId);

        try {
            $session = $this->startOrReusePickSession(
                $order,
                (int) $user->id
            );
        } catch (\Throwable $e) {
            $message = (string) $e->getMessage();
            $statusCode = $message === self::DELIVERY_APPROVAL_PENDING_MESSAGE || str_contains($message, 'diproses') || str_contains($message, 'aktif')
                ? 423
                : 422;

            return response()->json(['message' => $e->getMessage()], $statusCode);
        }

        return response()->json([
            'session_id' => $session->id,
            'pdf_url' => route('delivery.pick.pdf', [$order->id, $session->id]),
            'print_preview_url' => route('delivery.pick.print-preview', [$order->id, $session->id]),
            'scan_url' => route('delivery.pick.scan', [$order->id, $session->id]),
        ]);
    }

    public function startVerification($orderId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $order = DeliveryOrder::with('items')->findOrFail($orderId);

        try {
            $session = $this->startOrReusePickSession(
                $order,
                (int) $user->id,
                true
            );
        } catch (\Throwable $e) {
            $message = (string) $e->getMessage();
            $statusCode = $message === self::DELIVERY_APPROVAL_PENDING_MESSAGE || str_contains($message, 'diproses') || str_contains($message, 'aktif')
                ? 423
                : 422;

            return response()->json(['message' => $e->getMessage()], $statusCode);
        }

        return response()->json([
            'session_id' => $session->id,
            'verify_url' => route('delivery.pick.verify', [$order->id, $session->id]),
            'pdf_url' => route('delivery.pick.pdf', [$order->id, $session->id]),
            'print_preview_url' => route('delivery.pick.print-preview', [$order->id, $session->id]),
        ]);
    }

    public function showScan($orderId, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return redirect()->route('delivery.index')->with('error', 'Unauthorized.');
        }

        $session = DeliveryPickSession::with(['items.box.pallets.stockLocation', 'issues'])
            ->where('delivery_order_id', $orderId)
            ->findOrFail($sessionId);

        if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
            return redirect()->route('delivery.index')->with('error', 'Sesi ini dimiliki operator lain.');
        }

        $this->updateVerificationPhase($session, false);
        if ($session->status === 'cancelled') {
            return redirect()->route('delivery.pick.verification')->with('error', 'Sesi verifikasi sudah dibatalkan atau melewati batas 10 menit tanpa aktivitas. Silakan mulai kembali.');
        }

        if (in_array((string) $session->status, ['stale', 'cancelled'], true)) {
            return redirect()->route('delivery.index')->with('error', self::SESSION_RECALC_MESSAGE);
        }
        $order = DeliveryOrder::findOrFail($orderId);

        return view('operator.delivery.scan', compact('session', 'order'));
    }

    public function showVerificationScan($orderId, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return redirect()->route('delivery.index')->with('error', 'Unauthorized.');
        }

        $session = DeliveryPickSession::with(['items.box.pallets.stockLocation'])
            ->where('delivery_order_id', $orderId)
            ->findOrFail($sessionId);

        if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
            return redirect()->route('delivery.index')->with('error', 'Sesi ini dimiliki operator lain.');
        }

        $this->updateVerificationPhase($session, true);
        if ($session->status === 'cancelled') {
            return redirect()->route('delivery.pick.verification')->with('error', 'Sesi verifikasi sudah dibatalkan atau melewati batas 10 menit tanpa aktivitas. Silakan mulai kembali.');
        }

        if (in_array((string) $session->status, ['stale', 'cancelled'], true)) {
            return redirect()->route('delivery.index')->with('error', self::SESSION_RECALC_MESSAGE);
        }

        $order = DeliveryOrder::findOrFail($orderId);

        $verifiedBoxIds = collect($session->verification_box_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return view('operator.delivery.verify-scan', compact('session', 'order', 'verifiedBoxIds'));
    }

    private function updateVerificationPhase(DeliveryPickSession $session, bool $verification): void
    {
        DB::transaction(function () use ($session, $verification) {
            if (StockFreeze::lockedSession('domestic')) {
                return;
            }

            $locked = DeliveryPickSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (! $this->verificationActivityService->expireLocked($locked) && $locked->status === 'scanning') {
                $locked->verification_last_activity_at = $verification && ! $locked->items()->where('status', 'scanned')->exists()
                    ? now() : null;
                $locked->save();
            }
        });
        $session->refresh();
    }

    public function verificationActivity(Request $request, $sessionId)
    {
        $request->validate(['active' => ['required', 'boolean']]);
        $user = Auth::user();

        $result = StockFreeze::localTransaction(function () use ($request, $sessionId, $user) {
            $session = DeliveryPickSession::whereKey($sessionId)->lockForUpdate()->firstOrFail();
            if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
                return ['success' => false, 'message' => 'Sesi ini dimiliki operator lain.', 'status' => 403];
            }
            if ($this->verificationActivityService->expireLocked($session)) {
                return ['success' => false, 'message' => PickingVerificationActivityService::EXPIRED_MESSAGE, 'status' => 409];
            }
            if (! in_array($session->status, self::ACTIVE_LOCK_STATUSES, true)) {
                return ['success' => false, 'message' => 'Sesi tidak aktif. Silakan mulai kembali.', 'status' => 409];
            }

            // Polling alone must never extend the deadline. An old verification tab
            // must also not reactivate the timer after moving to final scanning.
            if ($session->status === 'scanning' && $session->verification_last_activity_at && $request->boolean('active')) {
                $session->verification_last_activity_at = now();
                $session->save();
            }

            return [
                'success' => true,
                'expires_in' => $session->status === 'scanning' && $session->verification_last_activity_at
                    ? max(0, (int) now()->diffInSeconds($session->verification_last_activity_at->copy()->addMinutes(PickingVerificationActivityService::TIMEOUT_MINUTES)))
                    : null,
                'status' => 200,
            ];
        });

        return response()->json($result, $result['status']);
    }

    public function cancel($sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $result = StockFreeze::localTransaction(function () use ($sessionId, $user) {
            $session = DeliveryPickSession::whereKey($sessionId)->lockForUpdate()->firstOrFail();

            if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
                return ['success' => false, 'message' => 'Sesi ini dimiliki operator lain.', 'status' => 403];
            }

            if (! in_array((string) $session->status, self::ACTIVE_LOCK_STATUSES, true)) {
                return ['success' => false, 'message' => 'Sesi tidak dapat dibatalkan.', 'status' => 409];
            }

            if ($session->status === 'blocked' && $user->role !== 'admin') {
                return [
                    'success' => false,
                    'message' => 'Sesi sedang diblokir karena issue scan. Tunggu approval admin, operator tidak dapat membatalkan sesi ini.',
                    'status' => 423,
                ];
            }

            DeliveryPickItem::where('pick_session_id', (int) $session->id)->lockForUpdate()->delete();
            DeliveryIssue::where('pick_session_id', (int) $session->id)->where('status', 'pending')->delete();

            $notes = trim((string) $session->approval_notes);
            $cancelNote = 'Sesi dibatalkan oleh '.($user->name ?? ('user #'.$user->id)).'.';

            $previousStatus = $session->status;
            $session->status = 'cancelled';
            $session->verification_box_ids = null;
            $session->verification_last_activity_at = null;
            $session->approval_notes = $notes !== '' ? ($notes.' | '.$cancelNote) : $cancelNote;
            $session->save();
            if ($order = $session->order()->first()) {
                app(DeliveryAnnouncementService::class)->sync($order);
            }
            AuditService::record('delivery_pick', 'cancelled', 'DeliveryPickSession', $session->id, $user->id,
                ['status' => $previousStatus], ['status' => 'cancelled', 'delivery_order_id' => $session->delivery_order_id],
                "Sesi picking #{$session->id} dibatalkan oleh {$user->name}.");

            return ['success' => true, 'message' => 'Proses scan dibatalkan dan lock box telah dilepas.', 'status' => 200];
        });

        return response()->json([
            'success' => (bool) ($result['success'] ?? false),
            'message' => $result['message'] ?? null,
        ], (int) ($result['status'] ?? 200));
    }

    public function scanBox(Request $request, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $session = DeliveryPickSession::find($sessionId);
        if ($session && $this->hasPendingAdditionalNotFullRequestForOrder((int) $session->delivery_order_id)) {
            return response()->json([
                'success' => false,
                'message' => self::DELIVERY_APPROVAL_PENDING_MESSAGE,
            ], 423);
        }

        $result = StockFreeze::localTransaction(function () use ($request, $sessionId, $user) {
            $session = DeliveryPickSession::whereKey($sessionId)->lockForUpdate()->firstOrFail();

            if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
                return ['success' => false, 'message' => 'Sesi ini dimiliki operator lain.', 'status' => 403];
            }

            if ($this->verificationActivityService->expireLocked($session)) {
                return ['success' => false, 'message' => PickingVerificationActivityService::EXPIRED_MESSAGE, 'status' => 409];
            }
            if (in_array($session->status, ['cancelled', 'pending'], true)) {
                return ['success' => false, 'message' => 'Sesi tidak aktif. Silakan mulai kembali.', 'status' => 409];
            }
            if ($session->status === 'scanning' && $session->verification_last_activity_at) {
                $session->verification_last_activity_at = null;
                $session->save();
            }

            if ($this->hasPendingAdditionalNotFullRequestForOrder((int) $session->delivery_order_id, true)) {
                return ['success' => false, 'message' => self::DELIVERY_APPROVAL_PENDING_MESSAGE, 'status' => 423];
            }

            if ($session->status === 'blocked') {
                return ['success' => false, 'message' => 'Scan diblokir. Tunggu approval admin.', 'status' => 423, 'session_status' => 'blocked'];
            }

            if ($session->status === 'stale') {
                return ['success' => false, 'message' => self::SESSION_RECALC_MESSAGE, 'status' => 409];
            }

            if ($session->status === 'completed') {
                return ['success' => false, 'message' => 'Session sudah completed.', 'status' => 409];
            }

            $submittedCode = $request->input('box_number');
            $boxNumber = is_scalar($submittedCode) ? trim((string) $submittedCode) : '';
            $scannedCode = $boxNumber === '' ? '(kosong)' : mb_substr($boxNumber, 0, 255);
            $box = $boxNumber !== '' && mb_strlen($boxNumber) <= 255
                ? Box::where('box_number', $boxNumber)->orderByDesc('identity_cycle')->lockForUpdate()->first()
                : null;

            if ($box && ($box->is_withdrawn || $box->isExpiryUnavailable())) {
                $issue = DeliveryIssue::create([
                    'pick_session_id' => $session->id,
                    'box_id' => $box->id,
                    'scanned_code' => $scannedCode,
                    'issue_type' => $box->is_withdrawn ? 'box_withdrawn' : 'box_expired',
                    'status' => 'pending',
                ]);

                $session->status = 'blocked';
                $session->save();
                AuditService::record('delivery_issue', 'created', 'DeliveryIssue', $issue->id, $user->id,
                    [], ['status' => 'pending', 'delivery_order_id' => $session->delivery_order_id,
                        'pick_session_id' => $session->id, 'box_number' => $box->box_number,
                        'scanned_code' => $scannedCode, 'issue_type' => $issue->issue_type],
                    "Issue scan {$issue->issue_type} memblokir sesi #{$session->id}.");

                return [
                    'success' => false,
                    'message' => $this->unavailableBoxScanMessage($box, true),
                    'status' => 422,
                    'session_status' => 'blocked',
                ];
            }

            $pickItem = $box
                ? DeliveryPickItem::where('pick_session_id', $session->id)
                    ->where('box_id', $box->id)
                    ->lockForUpdate()
                    ->first()
                : null;

            if (! $pickItem) {
                $issue = DeliveryIssue::create([
                    'pick_session_id' => $session->id,
                    'box_id' => $box?->id,
                    'scanned_code' => $scannedCode,
                    'issue_type' => 'scan_mismatch',
                    'status' => 'pending',
                ]);

                $session->status = 'blocked';
                $session->save();
                AuditService::record('delivery_issue', 'created', 'DeliveryIssue', $issue->id, $user->id,
                    [], ['status' => 'pending', 'delivery_order_id' => $session->delivery_order_id,
                        'pick_session_id' => $session->id, 'scanned_code' => $scannedCode,
                        'issue_type' => $issue->issue_type],
                    "Issue scan {$issue->issue_type} memblokir sesi #{$session->id}.");

                return ['success' => false, 'message' => 'Box tidak sesuai. Menunggu approval admin.', 'status' => 422, 'session_status' => 'blocked'];
            }

            $updated = DeliveryPickItem::whereKey($pickItem->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'scanned',
                    'scanned_at' => now(),
                    'scanned_by' => Auth::id(),
                ]);

            if ($updated === 0) {
                return ['success' => false, 'message' => 'Box sudah discan.', 'status' => 409];
            }

            AuditService::record('delivery_pick', 'scanned', 'DeliveryPickItem', $pickItem->id, $user->id,
                ['status' => 'pending'], ['status' => 'scanned', 'delivery_order_id' => $session->delivery_order_id,
                    'box_number' => $box->box_number, 'part_number' => $box->part_number,
                    'pcs_quantity' => (int) $box->pcs_quantity],
                "Box {$box->box_number} discan pada sesi #{$session->id}.");

            $remaining = DeliveryPickItem::where('pick_session_id', $session->id)
                ->where('status', 'pending')
                ->count();

            return [
                'success' => true,
                'message' => 'Scan berhasil.',
                'remaining' => $remaining,
                'box_id' => $box?->id,
                'status' => 200,
            ];
        });

        return response()->json([
            'success' => (bool) ($result['success'] ?? false),
            'message' => $result['message'] ?? null,
            'remaining' => $result['remaining'] ?? null,
            'box_id' => $result['box_id'] ?? null,
            'session_status' => $result['session_status'] ?? null,
        ], (int) ($result['status'] ?? 200));
    }

    public function verifyScanBox(Request $request, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $session = DeliveryPickSession::find($sessionId);
        if ($session && $this->hasPendingAdditionalNotFullRequestForOrder((int) $session->delivery_order_id)) {
            return response()->json([
                'success' => false,
                'message' => self::DELIVERY_APPROVAL_PENDING_MESSAGE,
            ], 423);
        }

        $result = StockFreeze::localTransaction(function () use ($request, $sessionId, $user) {
            $session = DeliveryPickSession::whereKey($sessionId)->lockForUpdate()->firstOrFail();

            if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
                return ['success' => false, 'message' => 'Sesi ini dimiliki operator lain.', 'status' => 403];
            }

            if ($this->verificationActivityService->expireLocked($session)) {
                return ['success' => false, 'message' => PickingVerificationActivityService::EXPIRED_MESSAGE, 'status' => 409];
            }
            if (in_array($session->status, ['cancelled', 'pending'], true)) {
                return ['success' => false, 'message' => 'Sesi tidak aktif. Silakan mulai kembali.', 'status' => 409];
            }
            if ($session->status === 'scanning' && $session->verification_last_activity_at) {
                $session->verification_last_activity_at = now();
                $session->save();
            }

            if ($this->hasPendingAdditionalNotFullRequestForOrder((int) $session->delivery_order_id, true)) {
                return ['success' => false, 'message' => self::DELIVERY_APPROVAL_PENDING_MESSAGE, 'status' => 423];
            }

            if ($session->status === 'blocked') {
                return ['success' => false, 'message' => 'Scan diblokir. Tunggu approval admin.', 'status' => 423, 'session_status' => 'blocked'];
            }

            if ($session->status === 'stale') {
                return ['success' => false, 'message' => self::SESSION_RECALC_MESSAGE, 'status' => 409];
            }

            if ($session->status === 'completed') {
                return ['success' => false, 'message' => 'Session sudah completed.', 'status' => 409];
            }

            $submittedCode = $request->input('box_number');
            $boxNumber = is_scalar($submittedCode) ? trim((string) $submittedCode) : '';
            $box = $boxNumber !== '' && mb_strlen($boxNumber) <= 255
                ? Box::where('box_number', $boxNumber)->orderByDesc('identity_cycle')->lockForUpdate()->first()
                : null;
            $isUnavailable = $box && ($box->is_withdrawn || $box->isExpiryUnavailable());
            $pickItemExists = $box && ! $isUnavailable && DeliveryPickItem::where('pick_session_id', $session->id)
                ->where('box_id', $box->id)
                ->exists();

            if (! $pickItemExists) {
                return [
                    'success' => false,
                    'message' => $isUnavailable
                        ? $this->unavailableBoxScanMessage($box, false)
                        : 'Box tidak sesuai daftar picking. Periksa ID Box dan coba lagi.',
                    'status' => 422,
                ];
            }

            $verifiedBoxIds = collect($session->verification_box_ids ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();

            $already = $verifiedBoxIds->contains((int) $box->id);
            if (! $already) {
                $verifiedBoxIds->push((int) $box->id);
                $session->verification_box_ids = $verifiedBoxIds->unique()->values()->all();
                $session->save();
                AuditService::record('delivery_pick', 'verified', 'DeliveryPickSession', $session->id, $user->id,
                    [], ['delivery_order_id' => $session->delivery_order_id, 'box_number' => $box->box_number,
                        'part_number' => $box->part_number, 'verified_count' => $verifiedBoxIds->count()],
                    "Box {$box->box_number} diverifikasi pada sesi #{$session->id}.");
            }

            $totalItems = DeliveryPickItem::where('pick_session_id', $session->id)->count();
            $remaining = max(0, $totalItems - $verifiedBoxIds->unique()->count());

            return [
                'success' => true,
                'message' => $already ? 'Box sudah diverifikasi.' : 'Scan verifikasi berhasil.',
                'remaining' => $remaining,
                'box_id' => $box->id,
                'status' => 200,
            ];
        });

        return response()->json([
            'success' => (bool) ($result['success'] ?? false),
            'message' => $result['message'] ?? null,
            'remaining' => $result['remaining'] ?? null,
            'box_id' => $result['box_id'] ?? null,
            'session_status' => $result['session_status'] ?? null,
        ], (int) ($result['status'] ?? 200));
    }

    public function approveIssue(Request $request, $issueId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_issues')) {
            return redirect()->back()->with('error', 'Unauthorized.');
        }

        $issueSessionId = DeliveryIssue::whereKey($issueId)->value('pick_session_id');
        if ($issueSessionId === null) {
            abort(404);
        }

        $approved = StockFreeze::localTransaction(function () use ($request, $issueId, $issueSessionId, $user) {
            $session = DeliveryPickSession::whereKey($issueSessionId)->lockForUpdate()->firstOrFail();
            $issue = DeliveryIssue::whereKey($issueId)->lockForUpdate()->firstOrFail();
            if ($issue->status !== 'pending') {
                return false;
            }

            $issue->status = 'approved';
            $issue->resolved_by = $user->id;
            $issue->resolved_at = now();
            $issue->notes = $request->input('notes');
            $issue->save();

            $previousStatus = $session->status;
            $session->status = 'scanning';
            $session->approved_by = $user->id;
            if ($session->verification_last_activity_at) {
                $session->verification_last_activity_at = now();
            }
            $session->approved_at = now();
            $session->approval_notes = $issue->notes;
            $session->save();

            AuditService::record('delivery_issue', 'approved', 'DeliveryIssue', $issue->id, $user->id,
                ['status' => 'pending', 'session_status' => $previousStatus],
                ['status' => 'approved', 'session_status' => 'scanning', 'delivery_order_id' => $session->delivery_order_id,
                    'pick_session_id' => $session->id, 'scanned_code' => $issue->scanned_code,
                    'issue_type' => $issue->issue_type, 'notes' => $issue->notes],
                "Issue scan #{$issue->id} disetujui, sesi #{$session->id} dibuka kembali.");

            return true;
        });
        if (! $approved) {
            return redirect()->back()->with('error', 'Issue sudah diproses sebelumnya.');
        }

        return redirect()->back()->with('success', 'Issue di-approve.');
    }

    public function complete(Request $request, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_pick')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        try {
            $result = StockFreeze::localTransaction(function () use ($sessionId, $user) {
                $session = DeliveryPickSession::with('creator')->whereKey($sessionId)->lockForUpdate()->firstOrFail();

                if ((int) $session->created_by !== (int) $user->id && $user->role !== 'admin') {
                    return ['success' => false, 'message' => 'Sesi ini dimiliki operator lain.', 'status' => 403];
                }

                if ($this->hasPendingAdditionalNotFullRequestForOrder((int) $session->delivery_order_id, true)) {
                    return ['success' => false, 'message' => self::DELIVERY_APPROVAL_PENDING_MESSAGE, 'status' => 423];
                }

                if ($session->status === 'completed') {
                    return ['success' => true, 'message' => 'Session sudah completed.'];
                }

                if ($this->verificationActivityService->expireLocked($session)) {
                    return ['success' => false, 'message' => PickingVerificationActivityService::EXPIRED_MESSAGE, 'status' => 409];
                }

                if ($session->status === 'stale') {
                    return ['success' => false, 'message' => self::SESSION_RECALC_MESSAGE, 'status' => 409];
                }

                if ($session->status === 'blocked') {
                    return ['success' => false, 'message' => 'Session diblokir.', 'status' => 423];
                }

                if ($session->status !== 'scanning') {
                    return ['success' => false, 'message' => 'Sesi tidak aktif. Silakan mulai kembali.', 'status' => 409];
                }

                $hasPendingIssue = DeliveryIssue::where('pick_session_id', $session->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->exists();
                if ($hasPendingIssue) {
                    return ['success' => false, 'message' => 'Ada issue scan yang belum di-approve.', 'status' => 423];
                }

                $order = DeliveryOrder::with(['items' => fn ($items) => $items->lockForUpdate()])
                    ->whereKey($session->delivery_order_id)->lockForUpdate()->first();
                if (! $order || ! in_array($order->status, self::PICKABLE_ORDER_STATUSES, true)) {
                    return ['success' => false, 'message' => 'DO tidak aktif atau belum disetujui untuk pengiriman.', 'status' => 409];
                }

                $sessionItems = DeliveryPickItem::query()
                    ->where('pick_session_id', $session->id)
                    ->lockForUpdate()
                    ->get();
                if ($sessionItems->isEmpty() || $sessionItems->contains(fn ($item) => $item->status !== 'scanned')) {
                    return ['success' => false, 'message' => 'Semua box wajib melalui scan final sebelum pengiriman diselesaikan.', 'status' => 422];
                }

                $requiredByPart = $order->items
                    ->mapWithKeys(fn ($item) => [
                        (string) $item->part_number => max(
                            0,
                            (int) $item->quantity - (int) $item->fulfilled_quantity
                        ),
                    ]);
                $pickedByPart = $sessionItems
                    ->groupBy('part_number')
                    ->map(fn ($items) => (int) $items->sum('pcs_quantity'));

                foreach ($pickedByPart as $partNumber => $pickedQty) {
                    $remaining = $requiredByPart->get($partNumber);
                    if ($remaining === null || $remaining === 0) {
                        $reason = $remaining === null
                            ? "Part {$partNumber} tidak ada di detail delivery."
                            : "Sisa kebutuhan part {$partNumber} sudah 0 PCS.";

                        return [
                            'success' => false,
                            'message' => "{$reason} Periksa delivery #{$order->id} dan picklist sesi #{$session->id} sebelum menghitung ulang.",
                            'status' => 409,
                        ];
                    }
                }

                foreach ($order->items as $orderItem) {
                    $requiredQty = max(0, (int) $orderItem->quantity - (int) $orderItem->fulfilled_quantity);
                    if ($requiredQty <= 0) {
                        continue;
                    }

                    $pickedQty = (int) ($pickedByPart[(string) $orderItem->part_number] ?? 0);

                    if ($pickedQty !== $requiredQty) {
                        return [
                            'success' => false,
                            'message' => $pickedQty < $requiredQty
                                ? 'Qty part '.$orderItem->part_number.' belum cukup untuk complete.'
                                : 'Qty part '.$orderItem->part_number.' melebihi kebutuhan delivery. Hitung ulang sesi picking.',
                            'status' => 422,
                        ];
                    }
                }

                $validatedStock = [];
                $auditBoxes = [];
                foreach ($sessionItems as $pickItem) {
                    $box = Box::whereKey($pickItem->box_id)->lockForUpdate()->first();
                    if (
                        ! $box
                        || $box->is_withdrawn
                        || $box->isExpiryUnavailable()
                        || (string) $box->part_number !== (string) $pickItem->part_number
                        || (int) $box->pcs_quantity !== (int) $pickItem->pcs_quantity
                    ) {
                        return [
                            'success' => false,
                            'message' => 'Data box pada sesi picking sudah berubah. Batalkan dan hitung ulang sesi picking.',
                            'status' => 409,
                        ];
                    }

                    if (
                        $box->assigned_delivery_order_id !== null
                        && (int) $box->assigned_delivery_order_id !== (int) $order->id
                    ) {
                        return [
                            'success' => false,
                            'message' => 'Assignment box sudah berpindah ke delivery lain. Hitung ulang sesi picking.',
                            'status' => 409,
                        ];
                    }

                    $pallet = $this->resolveStoredPalletForBox((int) $box->id, true);
                    if (! $pallet) {
                        return [
                            'success' => false,
                            'message' => 'Lokasi box pada sesi picking sudah tidak valid. Hitung ulang sesi picking.',
                            'status' => 409,
                        ];
                    }

                    $validatedStock[(int) $pickItem->id] = [
                        'box' => $box,
                        'pallet' => $pallet,
                    ];
                    $auditBoxes[(int) $pickItem->id] = [
                        'box_id' => (int) $box->id,
                        'box_number' => (string) $box->box_number,
                        'identity_cycle' => (int) ($box->identity_cycle ?? 1),
                        'part_number' => (string) $box->part_number,
                        'pcs_quantity' => (int) $box->pcs_quantity,
                        'warehouse_location' => $pallet->stockLocation->warehouse_location,
                    ];
                }

                foreach ($order->items as $orderItem) {
                    $requiredQty = max(0, (int) $orderItem->quantity - (int) $orderItem->fulfilled_quantity);
                    if ($requiredQty <= 0) {
                        continue;
                    }

                    $orderItem->fulfilled_quantity = (int) $orderItem->quantity;
                    $orderItem->save();
                }

                $batchId = (string) Str::uuid();

                foreach ($sessionItems as $pickItem) {
                    $box = $validatedStock[(int) $pickItem->id]['box'];
                    $pallet = $validatedStock[(int) $pickItem->id]['pallet'];
                    $palletItem = null;

                    if ($pallet) {
                        $palletItem = PalletItem::where('pallet_id', $pallet->id)
                            ->where('part_number', $box->part_number)
                            ->lockForUpdate()
                            ->first();
                    }

                    $existingWithdrawal = StockWithdrawal::where('pick_session_id', $session->id)
                        ->where('box_id', $box->id)
                        ->first();

                    if (! $existingWithdrawal) {
                        StockWithdrawal::create([
                            'withdrawal_batch_id' => $batchId,
                            'pick_session_id' => $session->id,
                            'user_id' => Auth::id(),
                            'pallet_item_id' => $palletItem?->id,
                            'box_id' => $box->id,
                            'part_number' => $box->part_number,
                            'pcs_quantity' => (int) $box->pcs_quantity,
                            'box_quantity' => 1,
                            'warehouse_location' => $auditBoxes[(int) $pickItem->id]['warehouse_location'],
                            'status' => 'completed',
                            'notes' => 'Delivery fulfillment (scan)',
                            'withdrawn_at' => now(),
                        ]);
                    }

                    $box->is_withdrawn = true;
                    $box->withdrawn_at = now();
                    $box->save();

                    $this->syncLinkedPalletsAfterBoxDeactivation($box);
                }

                $session = DeliveryPickSession::with('items')->findOrFail($session->id);
                $announcementBoxes = Box::withTrashed()->whereIn('id', $sessionItems->pluck('box_id'))
                    ->get(['box_number', 'part_number'])->all();

                $remainingAfterComplete = 0;
                foreach ($order->items as $orderItem) {
                    $remainingAfterComplete += max(0, (int) $orderItem->quantity - (int) $orderItem->fulfilled_quantity);
                }

                AuditService::logBatchStockWithdrawal($session, $auditBoxes, 'completed');

                $order->status = 'completed';
                $order->save();

                $session->status = 'completed';
                $session->completed_at = now();
                $session->completion_status = 'completed';
                $session->redo_until = now()->addDays(5);
                $session->save();
                app(DeliveryAnnouncementService::class)->sync($order, $announcementBoxes);
                AuditService::record('delivery_pick', 'completed', 'DeliveryPickSession', $session->id, $user->id,
                    ['status' => 'scanning'], ['status' => 'completed', 'delivery_order_id' => $order->id,
                        'box_count' => $session->items->count()],
                    "Sesi picking #{$session->id} selesai untuk DO #{$order->id}.");

                return [
                    'success' => true,
                    'message' => 'Delivery selesai.',
                ];
            });

            $statusCode = (int) ($result['status'] ?? 200);

            return response()->json([
                'success' => (bool) ($result['success'] ?? false),
                'message' => $result['message'] ?? null,
            ], $statusCode);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()],
                $e instanceof \Illuminate\Validation\ValidationException ? 422 : 500);
        }
    }

    public function redo(Request $request, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_redo')) {
            return redirect()->back()->with('error', 'Unauthorized.');
        }

        $session = DeliveryPickSession::with('order', 'items')->findOrFail($sessionId);

        if ($error = $this->getRedoEligibilityError($session)) {
            return redirect()->back()->with('error', $error);
        }

        $legacyRelocationCodes = (array) $request->input('relocation_locations', []);
        $singleRelocationCode = strtoupper(trim((string) $request->input('relocation_location', '')));
        if ($singleRelocationCode === '') {
            $singleRelocationCode = strtoupper(trim((string) (reset($legacyRelocationCodes) ?: '')));
        }

        DB::beginTransaction();
        try {
            StockFreeze::assertWritable('domestic');
            $session = DeliveryPickSession::with(['order', 'items'])
                ->whereKey($sessionId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($error = $this->getRedoEligibilityError($session)) {
                throw new \RuntimeException($error);
            }

            // Find all boxes from pick session items and get their withdrawals
            $boxIds = $session->items()->pluck('box_id')->toArray();
            $notFullBoxCount = 0;
            $notFullRequestsCount = 0;

            if (! empty($boxIds)) {
                $redoContext = $this->buildRedoContext($session, $boxIds);
                $withdrawals = $redoContext['withdrawals'];

                $targetPalletIds = $this->collectRedoTargetPalletIds(
                    $redoContext['allSessionBoxes'],
                    $withdrawals,
                    $redoContext['palletItemsById'],
                    $redoContext['boxPalletIdsByBoxId']
                );

                $locationCode = $singleRelocationCode;
                if ($locationCode === '') {
                    $locationCode = $this->getHistoricalLocationForPallet(
                        (int) ($targetPalletIds[0] ?? 0),
                        $redoContext
                    ) ?? '';
                }

                $locationCheck = $locationCode !== ''
                    ? $this->resolveRedoConsolidationLocation($locationCode)
                    : ['success' => true, 'location_code' => null];
                if (
                    ! $singleRelocationCode
                    && ! ($locationCheck['success'] ?? false)
                    && str_contains((string) ($locationCheck['message'] ?? ''), 'tidak ditemukan')
                ) {
                    $locationCheck = ['success' => true, 'location_code' => null];
                }
                if (! ($locationCheck['success'] ?? false)) {
                    DB::rollBack();

                    return redirect()->back()->with('error', (string) ($locationCheck['message'] ?? 'Redo gagal karena konflik lokasi.'));
                }

                // Capture every restored identity before mutation, using the server-resolved
                // destination rather than a stale first-pallet relation or a vacated origin.
                if ($redoContext['allSessionBoxes']->count() !== count($boxIds)) {
                    throw new \RuntimeException('Data box untuk Redo tidak lengkap. Stok tidak diubah.');
                }
                $auditBoxes = $redoContext['allSessionBoxes']->map(fn (Box $box) => [
                    'box_id' => (int) $box->id,
                    'box_number' => (string) $box->box_number,
                    'identity_cycle' => (int) ($box->identity_cycle ?? 1),
                    'part_number' => (string) $box->part_number,
                    'pcs_quantity' => (int) $box->pcs_quantity,
                    'warehouse_location' => $locationCheck['location_code'] ?? null,
                ])->all();

                $consolidatedPallet = $this->restoreBoxesToConsolidatedPallet(
                    $redoContext['allSessionBoxes'],
                );
                // Keep shared legacy boxes on the same server-created restoration pallet.
                $affectedPalletIds = [(int) $consolidatedPallet->id, ...$targetPalletIds];

                $this->reverseWithdrawalsAndRestorePalletItems($withdrawals, $redoContext['palletItemsById']);
                $this->restorePalletItemSummariesFromWithdrawals($withdrawals, $redoContext['palletItemsById']);
                $this->syncPalletSummariesFromActiveBoxes($affectedPalletIds);
                $notFullBoxCount = $this->resetSessionBoxAssignments($session, $redoContext['allSessionBoxes']);
                $notFullRequestsCount = $this->cancelNotFullRequestsForOrder((int) $session->order->id);
                $this->cancelPendingSessionsForOrder((int) $session->order->id);

                // Log not_full boxes restoration if any were affected
                if ($notFullBoxCount > 0 || $notFullRequestsCount > 0) {
                    AuditService::record(
                        'delivery_redo',
                        'not_full_restored',
                        'DeliveryPickSession',
                        $session->id,
                        $user->id,
                        [],
                        [
                            'restored_not_full_boxes' => $notFullBoxCount,
                            'cancelled_requests' => $notFullRequestsCount,
                        ],
                        "Redo delivery: {$notFullBoxCount} box not_full dikembalikan ke stok, {$notFullRequestsCount} request dibatalkan"
                    );
                }

                $this->rollbackOrderFulfilledQuantities($session->order, $withdrawals);

                $this->releaseEmptyPalletLocations($targetPalletIds);
                if (! empty($locationCheck['location_code'])) {
                    // Legacy payloads may supply a location, never the pallet to mutate.
                    $this->applyRedoLocationAssignments([
                        (int) $consolidatedPallet->id => $locationCheck['location_code'],
                    ]);
                }
                AuditService::logBatchStockWithdrawal($session, $auditBoxes, 'reversed');
            }

            $session->completion_status = 'redone';
            $session->save();

            // Log delivery redo
            AuditService::logDeliveryRedo($session->id, 'Pengambilan delivery di-redo oleh '.(Auth::user()?->name ?? 'system'));

            $order = $session->order;
            $order->status = 'processing';
            $order->save();
            $reversedNumbers = Box::withTrashed()->whereIn('id', $withdrawals->pluck('box_id'))->pluck('box_number')->all();
            app(DeliveryAnnouncementService::class)->sync($order, reversed: $reversedNumbers);

            DB::commit();

            // Build detailed success message
            $successMessage = $this->buildRedoSuccessMessage($notFullBoxCount, $notFullRequestsCount);

            return redirect()->back()->with('success', $successMessage);
        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('error', 'Redo gagal: '.$e->getMessage());
        }
    }

    public function redoOptions(Request $request, $sessionId)
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_redo')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        $session = DeliveryPickSession::with('items')->findOrFail($sessionId);

        if ($error = $this->getRedoEligibilityError($session)) {
            return response()->json([
                'success' => false,
                'message' => $error,
            ], 422);
        }

        $boxIds = $session->items()->pluck('box_id')->toArray();
        if (empty($boxIds)) {
            return response()->json([
                'success' => true,
                'targets' => [],
                'available_locations' => [],
            ]);
        }

        $redoContext = $this->buildRedoContext($session, $boxIds);
        $targetPalletIds = $this->collectRedoTargetPalletIds(
            $redoContext['allSessionBoxes'],
            $redoContext['withdrawals'],
            $redoContext['palletItemsById'],
            $redoContext['boxPalletIdsByBoxId']
        );

        $pallets = Pallet::with('stockLocation')
            ->whereIn('id', $targetPalletIds)
            ->get()
            ->keyBy('id');

        $targets = [];
        foreach ($targetPalletIds as $palletId) {
            $pallet = $pallets->get((int) $palletId);
            if (! $pallet) {
                continue;
            }

            $defaultCode = strtoupper((string) ($pallet->stockLocation?->warehouse_location ?: $this->getHistoricalLocationForPallet((int) $pallet->id, $redoContext)));
            if ($defaultCode === '' || $defaultCode === 'UNKNOWN') {
                $targets[] = [
                    'pallet_id' => (int) $pallet->id,
                    'pallet_number' => (string) $pallet->pallet_number,
                    'default_location' => null,
                    'conflict' => null,
                ];

                continue;
            }

            $masterLocation = MasterLocation::where('code', $defaultCode)->first();
            $conflict = null;
            if ($masterLocation) {
                $conflictState = $this->evaluateLocationConflictState($masterLocation, (int) $pallet->id, false);
                if ($conflictState['conflict']) {
                    $conflict = [
                        'location_code' => $defaultCode,
                        'occupying_pallet_id' => $conflictState['occupying_pallet_id'],
                        'occupying_pallet_number' => $conflictState['occupying_pallet_number'],
                    ];
                }
            }

            $targets[] = [
                'pallet_id' => (int) $pallet->id,
                'pallet_number' => (string) $pallet->pallet_number,
                'default_location' => $defaultCode,
                'conflict' => $conflict,
            ];
        }

        $locationSearch = trim((string) $request->query('q', ''));
        $availableLocations = MasterLocation::query()
            ->where('is_occupied', false)
            ->when($locationSearch !== '', function ($q) use ($locationSearch) {
                $q->where('code', 'like', '%'.strtoupper($locationSearch).'%');
            })
            ->orderBy('code')
            ->limit(20)
            ->get(['id', 'code'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'code' => (string) $row->code])
            ->values();

        return response()->json([
            'success' => true,
            'targets' => $targets,
            'available_locations' => $availableLocations,
        ]);
    }

    private function collectRedoTargetPalletIds($allSessionBoxes, $withdrawals, $palletItemsById, $boxPalletIdsByBoxId): array
    {
        $palletIds = [];

        foreach ($allSessionBoxes as $box) {
            if (! $box instanceof Box) {
                continue;
            }

            $boxId = (int) $box->getKey();
            $palletId = $this->resolveRedoPalletIdForBox(
                $box,
                $withdrawals,
                $palletItemsById,
                $boxPalletIdsByBoxId
            );
            if ($palletId > 0) {
                $palletIds[] = $palletId;
            }
        }

        return array_values(array_unique(array_filter($palletIds)));
    }

    private function resolveRedoConsolidationLocation(string $locationCode): array
    {
        $locationCode = strtoupper(trim($locationCode));
        $masterLocation = MasterLocation::where('code', $locationCode)
            ->lockForUpdate()
            ->first();

        if (! $masterLocation) {
            return [
                'success' => false,
                'message' => "Redo diblokir: lokasi {$locationCode} tidak ditemukan.",
            ];
        }

        $conflictState = $this->evaluateLocationConflictState($masterLocation, 0, true);
        if ($conflictState['conflict']) {
            return [
                'success' => false,
                'message' => "Redo diblokir: lokasi {$locationCode} sedang dipakai pallet {$conflictState['occupying_pallet_number']}.",
            ];
        }

        return [
            'success' => true,
            'location_code' => $locationCode,
        ];
    }

    private function restoreBoxesToConsolidatedPallet($allSessionBoxes): Pallet
    {
        $pallet = $this->palletNumberService->create();

        foreach ($allSessionBoxes as $box) {
            if (! $box instanceof Box) {
                continue;
            }

            if ($box->is_withdrawn) {
                $box->is_withdrawn = false;
                $box->withdrawn_at = null;
                $box->save();
            }

            $box->pallets()->sync([$pallet->id]);
        }

        return $pallet;
    }

    private function normalizeSharedRedoBoxes($boxes, $withdrawals, $palletItemsById, $boxPalletIdsByBoxId): void
    {
        foreach ($boxes as $box) {
            if (! $box instanceof Box || $box->pallets->count() < 2) {
                continue;
            }

            $palletId = $this->resolveRedoPalletIdForBox(
                $box,
                $withdrawals,
                $palletItemsById,
                $boxPalletIdsByBoxId
            );
            if ($palletId > 0) {
                $box->pallets()->sync([$palletId]);
            }
        }
    }

    private function releaseEmptyPalletLocations(array $palletIds): void
    {
        foreach (array_values(array_unique(array_filter($palletIds))) as $palletId) {
            $pallet = Pallet::find((int) $palletId);
            if (! $pallet || $pallet->hasStoredInventory()) {
                continue;
            }

            MasterLocation::where('current_pallet_id', (int) $palletId)
                ->lockForUpdate()
                ->update([
                    'is_occupied' => false,
                    'current_pallet_id' => null,
                    'updated_at' => now(),
                ]);

            StockLocation::where('pallet_id', (int) $palletId)
                ->lockForUpdate()
                ->delete();
        }
    }

    private function resolveRedoLocationAssignments(array $targetPalletIds, array $requestedRelocations, array $redoContext): array
    {
        if (empty($targetPalletIds)) {
            return [
                'success' => true,
                'assignments' => [],
            ];
        }

        $pallets = Pallet::with('stockLocation')
            ->whereIn('id', $targetPalletIds)
            ->get()
            ->keyBy('id');

        $requestedCodes = array_values($requestedRelocations);
        $duplicateRequestedCodes = collect($requestedCodes)
            ->countBy()
            ->filter(fn ($count) => $count > 1)
            ->keys()
            ->all();

        if (! empty($duplicateRequestedCodes)) {
            return [
                'success' => false,
                'message' => 'Satu lokasi relokasi tidak boleh dipakai untuk lebih dari satu pallet pada redo yang sama.',
            ];
        }

        $assignments = [];

        foreach ($targetPalletIds as $palletId) {
            $pallet = $pallets->get((int) $palletId);
            if (! $pallet) {
                continue;
            }

            $requestedCode = $requestedRelocations[(int) $palletId] ?? null;
            $targetCode = $requestedCode ?: ($pallet->stockLocation?->warehouse_location ?: $this->getHistoricalLocationForPallet((int) $palletId, $redoContext));
            if (! $targetCode || strtoupper($targetCode) === 'UNKNOWN') {
                continue;
            }

            $targetCode = strtoupper((string) $targetCode);

            $masterLocation = MasterLocation::where('code', $targetCode)
                ->lockForUpdate()
                ->first();

            if (! $masterLocation) {
                if ($requestedCode) {
                    return [
                        'success' => false,
                        'message' => "Redo diblokir: lokasi relokasi {$targetCode} tidak ditemukan.",
                    ];
                }

                // Legacy data: izinkan redo jika lokasi historis belum terdaftar di master location.
                continue;
            }

            $conflictState = $this->evaluateLocationConflictState($masterLocation, (int) $palletId, true);

            if ($conflictState['conflict']) {
                $occupyingLabel = $conflictState['occupying_pallet_number']
                    ?? ('ID '.(int) ($conflictState['occupying_pallet_id'] ?? 0));

                if (! $requestedCode) {
                    return [
                        'success' => false,
                        'message' => "Redo diblokir: lokasi {$targetCode} sedang dipakai pallet {$occupyingLabel}. Pindahkan pallet aktif atau kirim relokasi lokasi baru.",
                    ];
                }

                return [
                    'success' => false,
                    'message' => "Redo diblokir: lokasi relokasi {$targetCode} sedang dipakai pallet {$occupyingLabel}.",
                ];
            }

            $assignments[(int) $palletId] = $targetCode;
        }

        return [
            'success' => true,
            'assignments' => $assignments,
        ];
    }

    private function getHistoricalLocationForPallet(int $palletId, array $redoContext): ?string
    {
        $withdrawals = $redoContext['withdrawals'] ?? collect();
        $palletItemsById = $redoContext['palletItemsById'] ?? collect();
        $boxPalletIdsByBoxId = $redoContext['boxPalletIdsByBoxId'] ?? collect();

        foreach ($withdrawals as $w) {
            if ($w->pallet_item_id) {
                $palletItem = $palletItemsById->get((int) $w->pallet_item_id);
                if ($palletItem && (int) $palletItem->pallet_id === $palletId) {
                    return $w->warehouse_location;
                }
            }
            $boxId = (int) $w->box_id;
            if ($boxPalletIdsByBoxId->get($boxId) === $palletId) {
                return $w->warehouse_location;
            }
        }

        return null;
    }

    private function evaluateLocationConflictState(MasterLocation $masterLocation, int $targetPalletId, bool $cleanupStale): array
    {
        $occupyingPalletId = (int) ($masterLocation->current_pallet_id ?? 0);

        if (! $masterLocation->is_occupied || $occupyingPalletId <= 0 || $occupyingPalletId === $targetPalletId) {
            return [
                'conflict' => false,
                'occupying_pallet_id' => null,
                'occupying_pallet_number' => null,
            ];
        }

        $occupyingPallet = Pallet::with('stockLocation')->find($occupyingPalletId);
        if (! $occupyingPallet) {
            if ($cleanupStale) {
                $masterLocation->update([
                    'is_occupied' => false,
                    'current_pallet_id' => null,
                    'updated_at' => now(),
                ]);
            }

            return [
                'conflict' => false,
                'occupying_pallet_id' => null,
                'occupying_pallet_number' => null,
            ];
        }

        $locationCode = strtoupper((string) $masterLocation->code);
        $occupyingLocationCode = strtoupper((string) ($occupyingPallet->stockLocation?->warehouse_location ?? ''));

        $hasInventory = $occupyingPallet->hasStoredInventory();
        $occupyingInAnotherLocation = $occupyingLocationCode !== '' && $occupyingLocationCode !== $locationCode;

        if (! $hasInventory || $occupyingInAnotherLocation) {
            if ($cleanupStale) {
                $masterLocation->update([
                    'is_occupied' => false,
                    'current_pallet_id' => null,
                    'updated_at' => now(),
                ]);
            }

            return [
                'conflict' => false,
                'occupying_pallet_id' => null,
                'occupying_pallet_number' => null,
            ];
        }

        return [
            'conflict' => true,
            'occupying_pallet_id' => (int) $occupyingPallet->id,
            'occupying_pallet_number' => (string) ($occupyingPallet->pallet_number ?? ('ID '.$occupyingPallet->id)),
        ];
    }

    private function applyRedoLocationAssignments(array $assignments): void
    {
        foreach ($assignments as $palletId => $locationCode) {
            $palletId = (int) $palletId;
            $locationCode = strtoupper((string) $locationCode);

            if ($palletId <= 0 || $locationCode === '') {
                continue;
            }

            MasterLocation::where('current_pallet_id', $palletId)
                ->where('code', '!=', $locationCode)
                ->lockForUpdate()
                ->update([
                    'is_occupied' => false,
                    'current_pallet_id' => null,
                    'updated_at' => now(),
                ]);

            $masterLocation = MasterLocation::where('code', $locationCode)
                ->lockForUpdate()
                ->first();

            if (! $masterLocation) {
                throw new \RuntimeException("Lokasi {$locationCode} tidak ditemukan.");
            }

            if (
                $masterLocation->is_occupied
                && (int) $masterLocation->current_pallet_id !== $palletId
            ) {
                throw new \RuntimeException("Lokasi {$locationCode} sudah ditempati pallet lain.");
            }

            $pallet = Pallet::findOrFail($palletId);
            $this->locationAssignmentService->assign(
                (int) $masterLocation->id,
                $pallet
            );
        }
    }

    private function buildRedoContext(DeliveryPickSession $session, array $boxIds): array
    {
        $withdrawals = StockWithdrawal::where('status', 'completed')
            ->where(function ($query) use ($session, $boxIds) {
                $query->where('pick_session_id', $session->id)
                    ->orWhere(function ($legacy) use ($boxIds) {
                        $legacy->whereNull('pick_session_id')
                            ->whereIn('box_id', $boxIds);
                    });
            })
            ->get();

        $palletItemIds = $withdrawals
            ->pluck('pallet_item_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $palletItemsById = $palletItemIds->isEmpty()
            ? collect()
            : PalletItem::whereIn('id', $palletItemIds)->get()->keyBy('id');

        $boxPalletIdsByBoxId = DB::table('stock_inputs')
            ->join('pallet_boxes', 'pallet_boxes.pallet_id', '=', 'stock_inputs.pallet_id')
            ->whereIn('pallet_boxes.box_id', $boxIds)
            ->select('pallet_boxes.box_id', 'stock_inputs.pallet_id', 'stock_inputs.id')
            ->orderBy('stock_inputs.id', 'desc')
            ->get()
            ->groupBy('box_id')
            ->map(function ($rows) {
                return (int) optional($rows->first())->pallet_id;
            });

        $allSessionBoxes = Box::with('pallets')->whereIn('id', $boxIds)->get();

        return [
            'withdrawals' => $withdrawals,
            'palletItemsById' => $palletItemsById,
            'boxPalletIdsByBoxId' => $boxPalletIdsByBoxId,
            'allSessionBoxes' => $allSessionBoxes,
        ];
    }

    private function restoreBoxesToPallets($allSessionBoxes, $withdrawals, $palletItemsById, $boxPalletIdsByBoxId): array
    {
        $affectedPalletIds = [];

        foreach ($allSessionBoxes as $box) {
            if (! $box instanceof Box) {
                continue;
            }

            $boxId = (int) $box->getKey();
            $affectedPalletIds = array_merge(
                $affectedPalletIds,
                $box->pallets->pluck('id')->map(fn ($id) => (int) $id)->all()
            );

            if ($box->is_withdrawn) {
                $box->is_withdrawn = false;
                $box->withdrawn_at = null;
                $box->save();
            }

            $palletId = $this->resolveRedoPalletIdForBox(
                $box,
                $withdrawals,
                $palletItemsById,
                $boxPalletIdsByBoxId
            );

            if ($palletId > 0) {
                $pallet = Pallet::withTrashed()->whereKey($palletId)->lockForUpdate()->first();
                if ($pallet && $pallet->trashed()) {
                    $pallet->restore();
                }

                if ($pallet) {
                    $box->pallets()->sync([$palletId]);
                    $affectedPalletIds[] = $palletId;
                }
            }
        }

        return array_values(array_unique(array_filter($affectedPalletIds)));
    }

    private function reverseWithdrawalsAndRestorePalletItems($withdrawals, $palletItemsById): void
    {
        foreach ($withdrawals as $withdrawal) {
            if (! $withdrawal instanceof StockWithdrawal) {
                continue;
            }

            $withdrawal->status = 'reversed';
            $withdrawal->save();
        }
    }

    private function restorePalletItemSummariesFromWithdrawals($withdrawals, $palletItemsById): void
    {
        $restored = [];

        foreach ($withdrawals as $withdrawal) {
            if (! $withdrawal instanceof StockWithdrawal || ! $withdrawal->pallet_item_id) {
                continue;
            }

            $palletItem = $palletItemsById->get((int) $withdrawal->pallet_item_id);
            if (! $palletItem) {
                continue;
            }

            $key = (int) $palletItem->id;
            $restored[$key]['box_quantity'] = ($restored[$key]['box_quantity'] ?? 0) + (int) $withdrawal->box_quantity;
            $restored[$key]['pcs_quantity'] = ($restored[$key]['pcs_quantity'] ?? 0) + (int) $withdrawal->pcs_quantity;
        }

        foreach ($restored as $palletItemId => $quantities) {
            PalletItem::whereKey($palletItemId)->update($quantities);
        }
    }

    private function resolveRedoPalletIdForBox($box, $withdrawals, $palletItemsById, $boxPalletIdsByBoxId): int
    {
        $boxId = (int) $box->getKey();
        $boxWithdrawal = $withdrawals->firstWhere('box_id', $boxId);

        if ($boxWithdrawal instanceof StockWithdrawal && $boxWithdrawal->getAttribute('pallet_item_id')) {
            $palletItem = $palletItemsById->get((int) $boxWithdrawal->getAttribute('pallet_item_id'));
            if ($palletItem) {
                return (int) $palletItem->pallet_id;
            }
        }

        $mappedPalletId = (int) $boxPalletIdsByBoxId->get($boxId);
        if ($mappedPalletId > 0) {
            return $mappedPalletId;
        }

        return (int) optional($box->pallets->sortByDesc('pivot.id')->first())->id;
    }

    private function syncPalletSummariesFromActiveBoxes(array $palletIds): void
    {
        foreach (array_values(array_unique(array_filter($palletIds))) as $palletId) {
            $pallet = Pallet::withTrashed()->whereKey((int) $palletId)->lockForUpdate()->first();
            if (! $pallet || $pallet->trashed()) {
                continue;
            }

            $activeByPart = $pallet->activeBoxes()
                ->get(['boxes.id', 'boxes.part_number', 'boxes.pcs_quantity'])
                ->groupBy('part_number');

            $existingItems = PalletItem::where('pallet_id', $pallet->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('part_number');

            foreach ($existingItems as $partNumber => $item) {
                $boxes = $activeByPart->get($partNumber, collect());
                $item->box_quantity = $boxes->count();
                $item->pcs_quantity = (int) $boxes->sum('pcs_quantity');
                $item->save();
            }

            foreach ($activeByPart as $partNumber => $boxes) {
                if ($existingItems->has($partNumber)) {
                    continue;
                }

                PalletItem::create([
                    'pallet_id' => $pallet->id,
                    'part_number' => $partNumber,
                    'box_quantity' => $boxes->count(),
                    'pcs_quantity' => (int) $boxes->sum('pcs_quantity'),
                ]);
            }
        }
    }

    private function cancelPendingSessionsForOrder(int $orderId): void
    {
        $pendingSessions = DeliveryPickSession::where('delivery_order_id', $orderId)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->get();

        foreach ($pendingSessions as $pendingSession) {
            DeliveryPickItem::where('pick_session_id', (int) $pendingSession->id)
                ->lockForUpdate()
                ->delete();

            $pendingSession->status = 'cancelled';
            $pendingSession->approval_notes = 'Sesi assignment pending dibatalkan otomatis oleh redo.';
            $pendingSession->save();
        }
    }

    private function getRedoEligibilityError(DeliveryPickSession $session): ?string
    {
        if ((string) $session->status !== 'completed' || (string) $session->completion_status !== 'completed') {
            return 'Redo hanya dapat dilakukan satu kali pada sesi delivery yang sudah completed.';
        }

        if (! $session->redo_until || now()->greaterThan($session->redo_until)) {
            return 'Redo sudah kadaluarsa.';
        }

        return null;
    }

    private function resetSessionBoxAssignments(DeliveryPickSession $session, $allSessionBoxes): int
    {
        $notFullBoxCount = 0;

        foreach ($allSessionBoxes as $box) {
            if (! $box instanceof Box) {
                continue;
            }

            $box->refresh();

            if ($box->assigned_delivery_order_id == $session->order->id) {
                $box->assigned_delivery_order_id = null;
                $box->save();

                if ($box->is_not_full) {
                    $notFullBoxCount++;
                }
            }
        }

        return $notFullBoxCount;
    }

    private function cancelNotFullRequestsForOrder(int $orderId): int
    {
        $notFullRequestQuery = NotFullBoxRequest::where('delivery_order_id', $orderId)
            ->whereIn('status', ['approved', 'pending']);

        $notFullRequestsCount = (clone $notFullRequestQuery)->count();
        if ($notFullRequestsCount > 0) {
            $notFullRequestQuery->update(['status' => 'cancelled_by_redo']);
        }

        return $notFullRequestsCount;
    }

    private function rollbackOrderFulfilledQuantities(DeliveryOrder $order, $withdrawals): void
    {
        foreach ($order->items as $orderItem) {
            $totalReversed = $withdrawals
                ->where('part_number', $orderItem->part_number)
                ->sum('pcs_quantity');

            $orderItem->fulfilled_quantity = max(0, (int) $orderItem->fulfilled_quantity - (int) $totalReversed);
            $orderItem->save();
        }
    }

    private function buildRedoSuccessMessage(int $notFullBoxCount, int $notFullRequestsCount): string
    {
        $successMessage = 'Redo berhasil.';
        if ($notFullBoxCount > 0 || $notFullRequestsCount > 0) {
            $successMessage .= ' Stok yang ditarik dan box not_full telah dikembalikan ke inventori.';
            if ($notFullBoxCount > 0) {
                $successMessage .= " {$notFullBoxCount} box not_full dikembalikan.";
            }
            if ($notFullRequestsCount > 0) {
                $successMessage .= " {$notFullRequestsCount} request not_full dibatalkan.";
            }
        }

        return $successMessage;
    }

    public function pdf($orderId, $sessionId)
    {
        // Eager load with proper joins to get location
        $session = DeliveryPickSession::with([
            'items' => function ($q) {
                $q->with([
                    'box' => function ($q) {
                        $q->with([
                            'pallets' => function ($q) {
                                $q->with([
                                    'stockLocation' => function ($q) {
                                        $q->with('masterLocation');
                                    },
                                    'currentLocation',
                                ]);
                            },
                        ]);
                    },
                ]);
            },
        ])->where('delivery_order_id', $orderId)->findOrFail($sessionId);

        $this->authorizePickSessionView($session);

        $order = DeliveryOrder::with('items')->findOrFail($orderId);

        $pdf = Pdf::loadView('operator.delivery.picklist_pdf', compact('order', 'session'));

        return $pdf->stream('picklist-order-'.$order->id.'.pdf');
    }

    public function printPreview($orderId, $sessionId)
    {
        $session = DeliveryPickSession::with([
            'creator',
            'items' => function ($q) {
                $q->with([
                    'box' => function ($q) {
                        $q->with([
                            'pallets' => function ($q) {
                                $q->with([
                                    'stockLocation' => function ($q) {
                                        $q->with('masterLocation');
                                    },
                                    'currentLocation',
                                ]);
                            },
                        ]);
                    },
                ]);
            },
        ])->where('delivery_order_id', $orderId)->findOrFail($sessionId);

        $this->authorizePickSessionView($session);

        $order = DeliveryOrder::with('items')->findOrFail($orderId);

        return view('operator.delivery.picklist_print', compact('order', 'session'));
    }

    public function issues()
    {
        $user = Auth::user();
        if (! $user->canAccess('delivery_issues')) {
            return redirect()->route('dashboard')->with('error', 'Unauthorized.');
        }

        $issues = DeliveryIssue::with(['session.order'])
            ->where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->get();

        $historyIssues = DeliveryIssue::with(['session.order'])
            ->where('status', '!=', 'pending')
            ->orderBy('resolved_at', 'desc')
            ->orderBy('created_at', 'desc')
            ->limit(200)
            ->get();

        $exportIssues = \App\Models\ExportPickingIssue::open()->with(['returnPallet.plannedPallet', 'stockBox', 'reporter', 'part'])->orderByDesc('created_at')->get();
        $exportHistory = \App\Models\ExportPickingIssue::whereIn('status', ['returned', 'input_error'])->with(['approver', 'reporter', 'returnPallet.plannedPallet'])->orderByRaw('COALESCE(confirmed_at, approved_at) DESC')->limit(200)->get();
        $issues = $issues->concat($exportIssues)->sortByDesc('created_at')->values();
        $historyIssues = $historyIssues->concat($exportHistory)->sortByDesc(fn ($i) => $i instanceof \App\Models\ExportPickingIssue ? ($i->confirmed_at ?? $i->approved_at) : $i->resolved_at)->take(200)->values();
        $exportChoices = $exportIssues->isNotEmpty() ? app(\App\Services\ExportStockViewService::class)->choices() : ['pallets' => collect(), 'locations' => collect()];
        $exportParts = $exportIssues->contains('issue_type', 'unknown_box') ? \App\Models\PartSetting::orderBy('part_number')->get(['part_number', 'qty_box']) : collect();
        return view('operator.delivery.scan-issues', compact('issues', 'historyIssues', 'exportChoices', 'exportParts'));
    }

    public function lockManagement()
    {
        $user = Auth::user();
        if ($user->role !== 'admin') {
            return redirect()->route('dashboard')->with('error', 'Unauthorized.');
        }

        $activeLocks = DeliveryPickSession::with(['creator:id,name', 'order:id,customer_name,delivery_date,status'])
            ->withCount([
                'items',
                'issues as pending_issue_count' => function ($q) {
                    $q->where('status', 'pending');
                },
            ])
            ->whereIn('status', self::ACTIVE_LOCK_STATUSES)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        return view('operator.delivery.lock-management', compact('activeLocks'));
    }

    public function terminateLock(Request $request, $sessionId)
    {
        $user = Auth::user();
        if ($user->role !== 'admin') {
            return redirect()->route('dashboard')->with('error', 'Unauthorized.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $result = StockFreeze::localTransaction(function () use ($sessionId, $user, $validated) {
                $session = DeliveryPickSession::whereKey($sessionId)->lockForUpdate()->firstOrFail();

                if (! in_array((string) $session->status, self::ACTIVE_LOCK_STATUSES, true)) {
                    return ['success' => false, 'message' => 'Sesi tidak aktif atau sudah tidak terkunci.'];
                }

                DeliveryPickItem::where('pick_session_id', (int) $session->id)->lockForUpdate()->delete();
                DeliveryIssue::where('pick_session_id', (int) $session->id)->where('status', 'pending')->delete();

                $notes = trim((string) $session->approval_notes);
                $reason = trim((string) ($validated['reason'] ?? ''));
                $terminateNote = 'Force terminate oleh '.($user->name ?? ('user #'.$user->id)).': '.$reason;

                $previousStatus = $session->status;
                $session->status = 'cancelled';
                $session->verification_box_ids = null;
                $session->verification_last_activity_at = null;
                $session->approval_notes = $notes !== '' ? ($notes.' | '.$terminateNote) : $terminateNote;
                $session->save();
                if ($order = $session->order()->first()) {
                    app(DeliveryAnnouncementService::class)->sync($order);
                }
                AuditService::record('delivery_pick', 'terminated', 'DeliveryPickSession', $session->id, $user->id,
                    ['status' => $previousStatus], ['status' => 'cancelled', 'delivery_order_id' => $session->delivery_order_id,
                        'reason' => $reason], "Lock sesi picking #{$session->id} dihentikan oleh {$user->name}.");

                return [
                    'success' => true,
                    'message' => 'Lock berhasil dilepas untuk order #'.(int) $session->delivery_order_id.'.',
                ];
            });
        } catch (\Throwable $e) {
            return redirect()->route('delivery.pick.locks')->with('error', 'Gagal terminate lock: '.$e->getMessage());
        }

        if (! ($result['success'] ?? false)) {
            return redirect()->route('delivery.pick.locks')->with('error', (string) ($result['message'] ?? 'Terminate lock gagal.'));
        }

        return redirect()->route('delivery.pick.locks')->with('success', (string) $result['message']);
    }

    private function getReservedBoxesForOrder(int $orderId, string $partNumber, $deliveryDate = null, bool $lockRows = false)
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
                            ->whereIn('status', self::ACTIVE_LOCK_STATUSES);
                    });
            })
            ->orderBy('boxes.created_at', 'asc');

        if ($lockRows) {
            $query->lockForUpdate();
        }

        return $this->applyStoredLocationExistsFilter($query)->get();
    }

    private function getBoxesByFIFO(string $partNumber, int $requestedPcs, $deliveryDate = null, bool $lockRows = false)
    {
        $query = Box::query()
            ->forExactPart($partNumber)
            ->where('is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, '');
            })
            ->whereNull('boxes.assigned_delivery_order_id')
            ->whereNotIn('boxes.id', function ($q) {
                $q->select('box_id')
                    ->from('delivery_pick_items')
                    ->whereIn('pick_session_id', function ($q2) {
                        $q2->select('id')
                            ->from('delivery_pick_sessions')
                            ->whereIn('status', self::ACTIVE_LOCK_STATUSES);
                    });
            })
            ->orderBy('boxes.created_at', 'asc')
            ->select('boxes.*');

        $query = $this->applyStoredLocationExistsFilter($query);

        if ($lockRows) {
            $query->lockForUpdate();
        }

        $boxes = $query->get();

        $selected = collect();
        $remaining = $requestedPcs;

        foreach ($boxes as $box) {
            if ($remaining <= 0) {
                break;
            }

            if ((int) $box->pcs_quantity > $remaining) {
                continue;
            }

            $selected->push($box);
            $remaining -= (int) $box->pcs_quantity;
        }

        return $selected;
    }
}
