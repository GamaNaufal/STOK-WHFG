<?php

namespace App\Http\Controllers;

use App\Models\Box;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\DeliveryPickSession;
use App\Models\MasterLocation;
use App\Models\NotFullBoxRequest;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockInput;
use App\Models\StockLocation;
use App\Services\AuditService;
use App\Services\LocationAssignmentService;
use App\Services\PalletDeliveryLockService;
use App\Services\PalletNumberService;
use App\Services\StockFreeze;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class NotFullBoxRequestController extends Controller
{
    private const ACTIVE_PICK_STATUSES = ['pending', 'scanning', 'blocked', 'approved'];

    public function __construct(
        private readonly LocationAssignmentService $locationAssignmentService,
        private readonly PalletNumberService $palletNumberService,
        private readonly PalletDeliveryLockService $palletDeliveryLockService
    ) {
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        $sqlState = (string) ($e->getCode() ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $driverCode === 1062;
    }

    private function hasActivePickSession(int $deliveryOrderId, bool $lockRows = false): bool
    {
        $query = DeliveryPickSession::query()
            ->where('delivery_order_id', $deliveryOrderId)
            ->whereIn('status', self::ACTIVE_PICK_STATUSES);

        if ($lockRows) {
            $query->lockForUpdate();
        }

        return $query->exists();
    }

    private function getSupplementCapacity(
        int $deliveryOrderId,
        string $partNumber,
        bool $lockRows = false
    ): array {
        $itemQuery = DeliveryOrderItem::query()
            ->where('delivery_order_id', $deliveryOrderId)
            ->where('part_number', $partNumber);

        if ($lockRows) {
            $itemQuery->lockForUpdate();
        }

        $orderItem = $itemQuery->first();
        if (! $orderItem) {
            throw new \RuntimeException('Tipe pelengkap hanya dapat digunakan untuk part yang sudah ada dalam delivery order.');
        }

        $remainingQty = max(0, (int) $orderItem->quantity - (int) $orderItem->fulfilled_quantity);

        $assignedQuery = Box::query()
            ->active()
            ->where('assigned_delivery_order_id', $deliveryOrderId)
            ->where('part_number', $partNumber);

        if ($lockRows) {
            $assignedQuery->lockForUpdate();
        }

        $assignedQty = (int) $assignedQuery->get(['id', 'pcs_quantity'])->sum('pcs_quantity');

        return [
            'remaining_qty' => $remainingQty,
            'assigned_qty' => $assignedQty,
            'available_qty' => max(0, $remainingQty - $assignedQty),
        ];
    }

    private function assertSupplementFitsOrder(
        int $deliveryOrderId,
        string $partNumber,
        int $pcsQuantity,
        bool $lockRows = false
    ): void {
        $capacity = $this->getSupplementCapacity(
            $deliveryOrderId,
            $partNumber,
            $lockRows
        );

        if ($capacity['remaining_qty'] <= 0) {
            throw new \RuntimeException('Part delivery sudah terpenuhi dan tidak dapat menerima box pelengkap.');
        }

        if ($pcsQuantity > $capacity['available_qty']) {
            throw new \RuntimeException(
                "PCS box pelengkap melebihi kebutuhan delivery yang belum ter-cover ({$capacity['available_qty']} PCS)."
            );
        }
    }

    public function create()
    {
        if (request('scope') === 'export') return app(ExportNotFullController::class)->index(request());
        MasterLocation::query()
            ->where('is_occupied', true)
            ->whereNull('current_pallet_id')
            ->update([
                'is_occupied' => false,
                'updated_at' => now(),
            ]);

        MasterLocation::query()
            ->whereNotNull('current_pallet_id')
            ->whereDoesntHave('currentPallet')
            ->update([
                'is_occupied' => false,
                'current_pallet_id' => null,
                'updated_at' => now(),
            ]);

        $partNumbers = PartSetting::orderBy('part_number', 'asc')->get(['part_number', 'qty_box']);
        $deliveryOrders = DeliveryOrder::whereIn('status', ['approved', 'processing', 'partial'])
            ->orderBy('delivery_date', 'asc')
            ->get(['id', 'customer_name', 'delivery_date', 'status']);
        $pallets = Pallet::with('stockLocation')
            ->whereHas('stockLocation')
            ->orderBy('pallet_number', 'asc')
            ->get();
        $locations = MasterLocation::where('is_occupied', false)
            ->orderBy('code', 'asc')
            ->get();

        $historyRequests = NotFullBoxRequest::with(['deliveryOrder', 'approver'])
            ->where('requested_by', Auth::id())
            ->whereIn('status', ['approved', 'rejected'])
            ->orderBy('updated_at', 'desc')
            ->limit(50)
            ->get();

        return view('operator.box-not-full.create', compact('partNumbers', 'deliveryOrders', 'pallets', 'locations', 'historyRequests'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'box_number' => ['required', 'string', 'size:8', 'regex:/^\d+$/'],
            'part_number' => 'required|string',
            'pcs_quantity' => 'required|integer|min:1',
            'delivery_order_id' => 'required|integer|exists:delivery_orders,id',
            'reason' => 'required|string|min:3',
            'request_type' => 'required|in:supplement,additional',
            'target_type' => 'required|in:pallet,location',
            'target_pallet_id' => 'nullable|integer|exists:pallets,id',
            'target_location_id' => 'nullable|integer|exists:master_locations,id,scope,domestic',
        ], [
            'box_number.size' => 'ID Box harus 8 karakter.',
            'box_number.regex' => 'ID Box hanya boleh berisi angka.',
        ]);

        if (\App\Support\BoxIdentity::unavailable($request->box_number)) {
            return redirect()->back()->with('error', 'ID Box sudah terdaftar di sistem.')->withInput();
        }

        if (NotFullBoxRequest::where('box_number', $request->box_number)->where('status', 'pending')->exists()) {
            return redirect()->back()->with('error', 'ID Box sudah pernah diajukan.')->withInput();
        }

        $partNumber = (string) $request->part_number;
        $partSetting = $this->findExactPartSetting($partNumber);
        if (! $partSetting) {
            return redirect()->back()->with('error', 'No Part tidak ditemukan.')->withInput();
        }

        $fixedQty = (int) $partSetting->qty_box;
        if ((int) $request->pcs_quantity >= $fixedQty) {
            return redirect()->back()->with('error', 'PCS aktual harus lebih kecil dari fixed qty.')->withInput();
        }

        $deliveryOrder = DeliveryOrder::whereIn('status', ['approved', 'processing', 'partial'])
            ->find($request->delivery_order_id);
        if (! $deliveryOrder) {
            return redirect()->back()->with('error', 'Delivery yang dipilih tidak valid.')->withInput();
        }

        if ($this->hasActivePickSession((int) $deliveryOrder->id)) {
            return redirect()->back()
                ->with('error', 'Delivery sedang memiliki sesi picking aktif. Selesaikan atau batalkan sesi sebelum membuat request box not full.')
                ->withInput();
        }

        if ($request->request_type === 'supplement') {
            try {
                $this->assertSupplementFitsOrder(
                    (int) $deliveryOrder->id,
                    $partNumber,
                    (int) $request->pcs_quantity
                );
            } catch (\RuntimeException $e) {
                return redirect()->back()->with('error', $e->getMessage())->withInput();
            }
        }

        if ($request->target_type === 'pallet' && empty($request->target_pallet_id)) {
            return redirect()->back()->with('error', 'Pilih pallet tujuan.')->withInput();
        }

        if ($request->target_type === 'pallet') {
            $targetPallet = Pallet::with('stockLocation')->find($request->target_pallet_id);
            $targetLocationCode = $targetPallet?->stockLocation?->warehouse_location;
            if (! $targetPallet || ! $targetLocationCode || $targetLocationCode === 'Unknown') {
                return redirect()->back()->with('error', 'Pallet tujuan belum memiliki lokasi tersimpan yang valid.')->withInput();
            }
        }

        if ($request->target_type === 'location' && empty($request->target_location_id)) {
            return redirect()->back()->with('error', 'Pilih lokasi tujuan.')->withInput();
        }

        try {
            StockFreeze::localTransaction(function () use ($request, $partNumber, $fixedQty, $deliveryOrder) {
                $notFullRequest = NotFullBoxRequest::create([
                    'box_number' => $request->box_number,
                    'part_number' => $partNumber,
                    'pcs_quantity' => (int) $request->pcs_quantity,
                    'fixed_qty' => $fixedQty,
                    'reason' => $request->reason,
                    'request_type' => $request->request_type,
                    'delivery_order_id' => $deliveryOrder->id,
                    'requested_by' => Auth::id(),
                    'target_pallet_id' => $request->target_type === 'pallet' ? $request->target_pallet_id : null,
                    'target_location_id' => $request->target_type === 'location' ? $request->target_location_id : null,
                ]);
                AuditService::record('not_full_box', 'created', 'NotFullBoxRequest', $notFullRequest->id, Auth::id(), [], [
                    'status' => 'pending', 'box_number' => $notFullRequest->box_number,
                    'fixed_qty' => $fixedQty, 'customer_name' => $deliveryOrder->customer_name,
                    'part_number' => $partNumber, 'pcs_quantity' => (int) $notFullRequest->pcs_quantity,
                    'delivery_order_id' => $deliveryOrder->id, 'request_type' => $notFullRequest->request_type,
                    'reason' => $notFullRequest->reason,
                ], "Permintaan Box Not Full {$notFullRequest->box_number} dibuat.");
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyException($e)) {
                return redirect()->back()->with('error', 'ID Box sudah pernah diajukan.')->withInput();
            }

            throw $e;
        }

        return redirect()->back()->with('success', 'Permintaan Box Not Full berhasil dikirim ke Supervisi.');
    }

    public function approvals()
    {
        if (request('scope') === 'export') return app(ExportNotFullController::class)->index(request(), true);
        $requests = NotFullBoxRequest::with(['deliveryOrder', 'requester', 'targetPallet', 'targetLocation'])
            ->where('status', 'pending')
            ->orderBy('created_at', 'asc')
            ->get();

        $historyRequests = NotFullBoxRequest::with(['deliveryOrder', 'requester', 'approver'])
            ->whereIn('status', ['approved', 'rejected'])
            ->orderBy('updated_at', 'desc')
            ->limit(100)
            ->get();

        return view('supervisor.approvals', compact('requests', 'historyRequests'));
    }

    public function approve($id)
    {
        try {
            StockFreeze::localTransaction(function () use ($id) {
                $requestSnapshot = NotFullBoxRequest::whereKey($id)->firstOrFail();
                $deliveryOrder = DeliveryOrder::whereKey($requestSnapshot->delivery_order_id)
                    ->lockForUpdate()
                    ->first();
                if (! $deliveryOrder || ! in_array((string) $deliveryOrder->status, ['approved', 'processing', 'partial'], true)) {
                    throw new \RuntimeException('Delivery tujuan sudah tidak dapat menerima box not full.');
                }

                $request = NotFullBoxRequest::with(['deliveryOrder', 'targetLocation', 'targetPallet'])
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($request->status !== 'pending') {
                    throw new \RuntimeException('Status permintaan sudah diproses.');
                }

                if ((int) $request->delivery_order_id !== (int) $deliveryOrder->id) {
                    throw new \RuntimeException('Delivery tujuan request sudah berubah. Muat ulang data approval.');
                }

                if ($this->hasActivePickSession((int) $deliveryOrder->id, true)) {
                    throw new \RuntimeException(
                        'Delivery sedang memiliki sesi picking aktif. Selesaikan atau batalkan sesi sebelum approval box not full.'
                    );
                }

                $partSetting = PartSetting::where('part_number', $request->part_number)
                    ->lockForUpdate()
                    ->first();
                $currentFixedQty = (int) ($partSetting?->qty_box ?? 0);
                if (! $partSetting || (int) $request->pcs_quantity >= $currentFixedQty) {
                    throw new \RuntimeException('PCS request tidak lagi lebih kecil dari fixed qty Master Part saat ini.');
                }

                if ((int) $request->fixed_qty !== $currentFixedQty) {
                    $request->fixed_qty = $currentFixedQty;
                }

                if ($request->request_type === 'supplement') {
                    $this->assertSupplementFitsOrder(
                        (int) $request->delivery_order_id,
                        (string) $request->part_number,
                        (int) $request->pcs_quantity,
                        true
                    );
                }

                $pallet = $request->targetPallet;
                $locationCode = null;

                if (! $pallet) {
                    $location = $request->targetLocation;
                    if (! $location) {
                        throw new \RuntimeException('Lokasi tidak tersedia.');
                    }

                    $pallet = $this->createNewPallet();
                    $location = $this->locationAssignmentService->assign(
                        (int) $location->id,
                        $pallet
                    );
                    $locationCode = $location->warehouse_location;
                } else {
                    $pallet = Pallet::whereKey($pallet->id)->lockForUpdate()->firstOrFail();
                    $blockingBox = $this->palletDeliveryLockService->blockingBoxForPallets([(int) $pallet->id], true);
                    if ($blockingBox) {
                        throw new \RuntimeException('Pallet tujuan tidak dapat diubah karena box '.$blockingBox->box_number.' sedang dalam proses delivery aktif.');
                    }
                    $locationCode = $pallet->stockLocation?->warehouse_location;
                    if (! $locationCode || $locationCode === 'Unknown') {
                        throw new \RuntimeException('Pallet tujuan belum memiliki lokasi tersimpan yang valid.');
                    }
                }

                if (\App\Support\BoxIdentity::occupied($request->box_number, null, true)) {
                    throw new \RuntimeException('ID Box sudah terdaftar di sistem.');
                }

                $box = Box::create([
                    'box_number' => $request->box_number,
                    'part_number' => $request->part_number,
                    'pcs_quantity' => $request->pcs_quantity,
                    'qr_code' => $request->box_number.'|'.$request->part_number.'|'.$request->pcs_quantity,
                    'user_id' => $request->requested_by,
                    'qty_box' => $request->fixed_qty,
                    'is_not_full' => true,
                    'not_full_reason' => $request->reason,
                    'assigned_delivery_order_id' => $request->delivery_order_id,
                ]);

                $pallet->boxes()->attach($box->id);

                $palletItem = PalletItem::firstOrCreate(
                    ['pallet_id' => $pallet->id, 'part_number' => $request->part_number],
                    ['box_quantity' => 0, 'pcs_quantity' => 0]
                );
                $palletItem = PalletItem::whereKey($palletItem->id)->lockForUpdate()->firstOrFail();
                $palletItem->box_quantity = (int) $palletItem->box_quantity + 1;
                $palletItem->pcs_quantity = (int) $palletItem->pcs_quantity + (int) $request->pcs_quantity;
                $palletItem->save();

                if ($request->request_type === 'additional') {
                    $orderItem = DeliveryOrderItem::where('delivery_order_id', $request->delivery_order_id)
                        ->where('part_number', $request->part_number)
                        ->lockForUpdate()
                        ->first();
                    if ($orderItem) {
                        $orderItem->quantity = (int) $orderItem->quantity + (int) $request->pcs_quantity;
                        $orderItem->save();
                    } else {
                        DeliveryOrderItem::create([
                            'delivery_order_id' => $request->delivery_order_id,
                            'part_number' => $request->part_number,
                            'quantity' => $request->pcs_quantity,
                            'fulfilled_quantity' => 0,
                        ]);
                    }
                }

                $stockInput = StockInput::create([
                    'pallet_id' => $pallet->id,
                    'pallet_item_id' => $palletItem->id,
                    'user_id' => Auth::id(),
                    'warehouse_location' => $locationCode ?? 'Unknown',
                    'pcs_quantity' => $request->pcs_quantity,
                    'box_quantity' => 1,
                    'stored_at' => now(),
                    'part_numbers' => [$request->part_number],
                ]);

                DB::table('stock_input_boxes')->insert([
                    'stock_input_id' => $stockInput->id,
                    'box_id' => $box->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                AuditService::logStockInput($stockInput, 'created');

                $request->status = 'approved';
                $request->approved_by = Auth::id();
                $request->approved_at = now();
                $request->box_id = $box->id;
                $request->target_location_code = $locationCode;
                $request->save();
                AuditService::record('not_full_box', 'approved', 'NotFullBoxRequest', $request->id, Auth::id(),
                    ['status' => 'pending'], [
                        'status' => 'approved', 'box_number' => $request->box_number,
                        'fixed_qty' => $request->fixed_qty, 'request_type' => $request->request_type,
                        'reason' => $request->reason, 'pallet_number' => $pallet->pallet_number,
                        'stored_at' => $box->created_at?->toDateTimeString(),
                        'part_number' => $request->part_number, 'pcs_quantity' => (int) $request->pcs_quantity,
                        'delivery_order_id' => $request->delivery_order_id, 'warehouse_location' => $locationCode,
                    ], "Permintaan Box Not Full {$request->box_number} disetujui.");
            });

            return redirect()->back()->with('success', 'Permintaan berhasil di-approve.');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Not Full approval error: '.$e->getMessage());

            $message = $e instanceof QueryException && $this->isDuplicateKeyException($e)
                ? 'Lokasi baru saja digunakan oleh proses lain. Silakan pilih lokasi lain atau pallet existing.'
                : ($e instanceof \RuntimeException
                    ? $e->getMessage()
                    : 'Gagal approve. Data belum disimpan. Silakan coba lagi.');

            return redirect()->back()->with('error', $message);
        }
    }

    public function reject($id)
    {
        try {
            StockFreeze::localTransaction(function () use ($id) {
                $request = NotFullBoxRequest::whereKey($id)->lockForUpdate()->firstOrFail();

                if ($request->status !== 'pending') {
                    throw new \RuntimeException('Status permintaan sudah diproses.');
                }

                $request->status = 'rejected';
                $request->approved_by = Auth::id();
                $request->approved_at = now();
                $request->save();
                AuditService::record('not_full_box', 'rejected', 'NotFullBoxRequest', $request->id, Auth::id(),
                    ['status' => 'pending'], [
                        'status' => 'rejected', 'box_number' => $request->box_number,
                        'fixed_qty' => $request->fixed_qty, 'request_type' => $request->request_type, 'reason' => $request->reason,
                        'part_number' => $request->part_number, 'pcs_quantity' => (int) $request->pcs_quantity,
                        'delivery_order_id' => $request->delivery_order_id,
                    ], "Permintaan Box Not Full {$request->box_number} ditolak.");
            });

            return redirect()->back()->with('success', 'Permintaan ditolak.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    private function createNewPallet(): Pallet
    {
        return $this->palletNumberService->create();
    }
}
