<?php

namespace App\Http\Controllers;

use App\Models\Box;
use App\Models\MasterLocation;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\StockInput;
use App\Models\StockLocation;
use App\Services\AuditService;
use App\Services\LocationAssignmentService;
use App\Services\PalletDeliveryLockService;
use App\Services\PalletNumberService;
use App\Services\StockFreeze;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class StockInputController extends Controller
{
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

    private function scanStatePayload(): array
    {
        $pendingBox = session('pending_box');
        $hasPending = is_array($pendingBox) && ! empty($pendingBox['box_number']);

        return [
            'expected_step' => $hasPending ? 'part' : 'barcode',
            'pending_box_number' => $hasPending ? (string) $pendingBox['box_number'] : null,
        ];
    }

    private function resolveActivePallet(): Pallet
    {
        $pallet_id = session('current_pallet_id');
        $pallet = $pallet_id ? Pallet::find($pallet_id) : null;

        if ($pallet) {
            return $pallet;
        }

        $pallet = $this->palletNumberService->create();

        session([
            'current_pallet_id' => $pallet->id,
            'current_pallet_source' => 'new',
        ]);

        return $pallet;
    }

    public function index()
    {
        return view('operator.stock-input.index');
    }

    public function searchExistingPallet(Request $request)
    {
        $query = trim((string) $request->query('q', ''));

        $pallets = Pallet::query()
            ->with(['stockLocation'])
            ->withCount('activeBoxes')
            ->whereHas('stockLocation')
            ->whereHas('activeBoxes')
            ->when($query !== '', function ($q) use ($query) {
                $q->where('pallet_number', 'like', '%'.$query.'%');
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(function (Pallet $pallet) {
                return [
                    'id' => $pallet->id,
                    'pallet_number' => $pallet->pallet_number,
                    'warehouse_location' => $pallet->stockLocation?->warehouse_location,
                    'total_boxes' => (int) $pallet->active_boxes_count,
                ];
            })
            ->values();

        return response()->json($pallets);
    }

    public function selectExistingPallet(Request $request)
    {
        $validated = $request->validate([
            'pallet_id' => 'required|integer|exists:pallets,id',
        ]);

        if (session()->has('pending_box')) {
            return response()->json([
                'success' => false,
                'message' => 'Selesaikan scan No Part box yang sedang pending terlebih dahulu.',
                ...$this->scanStatePayload(),
            ], 422);
        }

        $pallet = Pallet::with('stockLocation')->findOrFail($validated['pallet_id']);

        if (! $pallet->stockLocation) {
            return response()->json([
                'success' => false,
                'message' => 'Pallet ini belum punya lokasi tersimpan dan tidak bisa dipilih sebagai pallet existing.',
            ], 422);
        }

        if (! $pallet->activeBoxes()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Pallet ini sudah kosong dan tidak bisa dipilih sebagai pallet existing.',
            ], 422);
        }

        $currentPalletId = session('current_pallet_id');
        $currentPalletSource = session('current_pallet_source', 'new');

        if ($currentPalletId && (int) $currentPalletId === (int) $pallet->id) {
            session([
                'current_pallet_id' => $pallet->id,
                'current_pallet_source' => 'existing',
            ]);

            return response()->json([
                'success' => true,
                'pallet_id' => $pallet->id,
                'pallet_number' => $pallet->pallet_number,
                'warehouse_location' => $pallet->stockLocation->warehouse_location,
                'message' => 'Pallet existing sudah aktif.',
            ]);
        }

        if ($currentPalletId && (int) $currentPalletId !== (int) $pallet->id) {
            $currentPallet = Pallet::with(['stockLocation'])->find($currentPalletId);

            if ($currentPallet) {
                if ($currentPalletSource === 'new' && $currentPallet->boxes()->count() === 0 && ! $currentPallet->stockLocation) {
                    StockFreeze::localTransaction(fn () => $currentPallet->delete());
                }
            }
        }

        session([
            'current_pallet_id' => $pallet->id,
            'current_pallet_source' => 'existing',
        ]);

        return response()->json([
            'success' => true,
            'pallet_id' => $pallet->id,
            'pallet_number' => $pallet->pallet_number,
            'warehouse_location' => $pallet->stockLocation->warehouse_location,
            'message' => 'Pallet existing berhasil dipilih.',
        ]);
    }

    // API untuk scan Barcode box (dari hardware scanner)
    public function scanBarcode(Request $request)
    {
        $request->merge([
            'barcode' => preg_replace('/[[:cntrl:][:space:]]+/', '', (string) $request->input('barcode', '')),
        ]);

        $validated = $request->validate([
            'barcode' => ['bail', 'required', 'digits:8'],
        ], [
            'barcode.digits' => 'ID Box harus 8 angka.',
        ]);

        $barcode = $validated['barcode'];

        // Pastikan tidak ada box pending yang belum di-scan no part
        if (session()->has('pending_box')) {
            return response()->json([
                'success' => false,
                'message' => 'Selesaikan scan No Part untuk box sebelumnya terlebih dahulu.',
                ...$this->scanStatePayload(),
            ], 400);
        }

        // Jika box sudah ada di DB dan sudah tersimpan, tolak
        $existingBox = Box::identityHeld()->where('box_number', $barcode)->first();
        if (! $existingBox && \App\Support\BoxIdentity::unavailable($barcode)) {
            return response()->json(['success' => false, 'message' => 'ID Box masih digunakan atau sedang disiapkan pada lokal/ekspor.', ...$this->scanStatePayload()], 400);
        }
        if ($existingBox) {
            if (
                $existingBox->is_withdrawn
                || $existingBox->isExpiryUnavailable()
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Box ini sudah tidak aktif dan tidak dapat dimasukkan ulang.',
                    ...$this->scanStatePayload(),
                ], 400);
            }

            $existingPallet = $existingBox->pallets()
                ->whereNull('pallets.deleted_at')
                ->whereHas('stockLocation', function ($q) {
                    $q->whereNotNull('warehouse_location')
                        ->where('warehouse_location', '!=', 'Unknown');
                })
                ->first();

            if ($existingPallet) {
                return response()->json([
                    'success' => false,
                    'message' => 'Box ini sudah tersimpan di palet '.$existingPallet->pallet_number,
                    ...$this->scanStatePayload(),
                ], 400);
            }
        }

        try {
            $pallet = $this->resolveActivePallet();
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                ...$this->scanStatePayload(),
            ], 422);
        }

        // Check if box already scanned dalam session ini
        $scannedBoxes = session('scanned_boxes', []);
        $boxAlreadyScanned = collect($scannedBoxes)->contains('box_number', $barcode);
        if ($boxAlreadyScanned) {
            return response()->json([
                'success' => false,
                'message' => 'Box '.$barcode.' sudah di-scan dalam palet ini',
                ...$this->scanStatePayload(),
            ], 400);
        }

        // Simpan sementara sebagai pending box sampai no part di-scan
        session(['pending_box' => [
            'box_number' => $barcode,
            'box_id' => $existingBox?->id,
            'expected_cycle' => \App\Support\BoxIdentity::lastCycle($barcode),
        ]]);

        return response()->json([
            'success' => true,
            'pallet_id' => $pallet->id,
            'pallet_number' => $pallet->pallet_number,
            'has_stock_location' => (bool) $pallet->stockLocation()->exists(),
            'warehouse_location' => $pallet->stockLocation?->warehouse_location,
            'box_number' => $barcode,
            'message' => 'Scan No Part untuk konfirmasi.',
            ...$this->scanStatePayload(),
        ]);
    }

    // API untuk scan No Part (konfirmasi setelah scan box)
    public function scanPartNumber(Request $request)
    {
        $validated = $request->validate([
            'part_number' => 'required|string',
            'pcs_quantity' => 'nullable|integer|min:1',
        ]);

        $pendingBox = session('pending_box');
        if (! $pendingBox) {
            return response()->json([
                'success' => false,
                'message' => 'Scan box terlebih dahulu.',
                ...$this->scanStatePayload(),
            ], 400);
        }

        $partNumber = $validated['part_number'];

        if (! array_key_exists('expected_cycle', $pendingBox)
            && \App\Support\BoxIdentity::lastCycle($pendingBox['box_number']) > 0) {
            session()->forget('pending_box');

            return response()->json([
                'success' => false,
                'message' => 'Acuan penggunaan ID Box belum tercatat pada scan lama. Scan ID Box ulang.',
                ...$this->scanStatePayload(),
            ], 422);
        }

        $partSetting = $this->findExactPartSetting($partNumber);
        if (! $partSetting) {
            return response()->json([
                'success' => false,
                'message' => 'No Part belum terdaftar di Master Part.',
                ...$this->scanStatePayload(),
            ], 400);
        }

        $fixedQty = (int) $partSetting->qty_box;
        $pcsQuantity = $validated['pcs_quantity'] ?? $fixedQty;

        if ($pcsQuantity > $fixedQty) {
            return response()->json([
                'success' => false,
                'message' => 'Qty box tidak boleh melebihi fixed qty.',
                ...$this->scanStatePayload(),
            ], 422);
        }

        if ($pcsQuantity < $fixedQty) {
            return response()->json([
                'success' => false,
                'message' => 'Box not full wajib diajukan melalui menu Request Box Not Full dan menunggu approval Supervisi.',
                'requires_not_full_approval' => true,
                'not_full_request_url' => route('box-not-full.create'),
                ...$this->scanStatePayload(),
            ], 422);
        }

        $pallet_id = session('current_pallet_id');
        $pallet = $pallet_id ? Pallet::find($pallet_id) : null;
        if (! $pallet) {
            session()->forget('pending_box');

            return response()->json([
                'success' => false,
                'message' => 'Palet tidak ditemukan. Ulangi scan box.',
                ...$this->scanStatePayload(),
            ], 400);
        }

        // Simpan ke session untuk preview
        $scannedBoxes = session('scanned_boxes', []);
        $boxAlreadyScanned = collect($scannedBoxes)->contains('box_number', $pendingBox['box_number']);
        if ($boxAlreadyScanned) {
            session()->forget('pending_box');

            return response()->json([
                'success' => false,
                'message' => 'Box '.$pendingBox['box_number'].' sudah di-scan dalam palet ini',
                ...$this->scanStatePayload(),
            ], 400);
        }

        $scannedBoxes[] = [
            'box_number' => $pendingBox['box_number'],
            'box_id' => $pendingBox['box_id'] ?? null,
            'expected_cycle' => $pendingBox['expected_cycle'] ?? \App\Support\BoxIdentity::lastCycle($pendingBox['box_number']),
            'part_number' => $partNumber,
            'pcs_quantity' => $pcsQuantity,
            'qty_box' => $fixedQty,
            'is_not_full' => false,
            'not_full_reason' => null,
            'delivery_order_id' => null,
        ];
        session(['scanned_boxes' => $scannedBoxes]);

        session()->forget('pending_box');

        return response()->json([
            'success' => true,
            'pallet_id' => $pallet->id,
            'pallet_number' => $pallet->pallet_number,
            'has_stock_location' => (bool) $pallet->stockLocation()->exists(),
            'warehouse_location' => $pallet->stockLocation?->warehouse_location,
            'box_number' => $pendingBox['box_number'],
            'part_number' => $partNumber,
            'qty_box' => $fixedQty,
            'pcs_quantity' => $pcsQuantity,
            'is_not_full' => false,
            'boxes_in_pallet' => count($scannedBoxes),
            ...$this->scanStatePayload(),
        ]);
    }

    // API untuk scan QR box dan create/update palet
    public function scanBox(Request $request)
    {
        $validated = $request->validate([
            'qr_data' => 'required|string',
        ]);

        $qrData = $validated['qr_data'];

        // Parse QR data: box_number|part_number|pcs_quantity
        $parts = explode('|', $qrData);

        if (count($parts) !== 3) {
            return response()->json([
                'success' => false,
                'message' => 'Format QR code tidak valid',
            ], 400);
        }

        $box_number = $parts[0];
        $part_number = $parts[1];
        $pcs_quantity = (int) $parts[2];

        if (! preg_match('/^\d{8}$/', $box_number)) {
            return response()->json([
                'success' => false,
                'message' => 'ID Box harus 8 angka.',
            ], 422);
        }

        // Verify box exists in database
        $box = Box::identityHeld()->where('box_number', $box_number)->first();

        if (! $box || $box->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Box tidak ditemukan di sistem',
            ], 404);
        }

        if ($box->is_withdrawn || $box->isExpiryUnavailable()) {
            return response()->json([
                'success' => false,
                'message' => 'Box sudah tidak aktif dan tidak dapat dimasukkan ulang.',
            ], 422);
        }

        if (
            (string) $box->part_number !== (string) $part_number
            || (int) $box->pcs_quantity !== $pcs_quantity
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Data QR tidak sesuai dengan data box terbaru. Cetak ulang QR box.',
            ], 422);
        }

        // Check if box already attached to a pallet with stock location (SUDAH TERSIMPAN)
        $existingPallet = $box->pallets()
            ->whereNull('pallets.deleted_at')
            ->whereHas('stockLocation', function ($q) {
                $q->whereNotNull('warehouse_location')
                    ->where('warehouse_location', '!=', 'Unknown');
            })
            ->first();

        if ($existingPallet) {
            return response()->json([
                'success' => false,
                'message' => 'Box ini sudah tersimpan di palet '.$existingPallet->pallet_number,
            ], 400);
        }

        try {
            $pallet = $this->resolveActivePallet();
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        // Check if box already in this pallet
        $existingBox = $pallet->boxes()->where('box_id', $box->id)->first();
        if ($existingBox) {
            return response()->json([
                'success' => false,
                'message' => 'Box ini sudah di-scan dalam palet ini',
            ], 400);
        }

        // Check if box already scanned dalam session ini (untuk prevent duplikat dalam satu pallet)
        $scannedBoxes = session('scanned_boxes', []);
        $boxAlreadyScanned = collect($scannedBoxes)->contains('box_id', $box->id);

        if ($boxAlreadyScanned) {
            return response()->json([
                'success' => false,
                'message' => 'Box '.$box_number.' sudah di-scan. Setiap box hanya bisa di-scan sekali karena kode QR-nya unik!',
            ], 400);
        }

        // JANGAN attach box ke palet di sini! Hanya simpan ke session untuk preview
        // Akan di-attach saat user klik Save
        $scannedBoxes[] = [
            'box_id' => $box->id,
            'expected_cycle' => (int) $box->identity_cycle,
            'box_number' => $box_number,
            'part_number' => $part_number,
            'pcs_quantity' => $pcs_quantity,
        ];
        session(['scanned_boxes' => $scannedBoxes]);

        return response()->json([
            'success' => true,
            'pallet_id' => $pallet->id,
            'pallet_number' => $pallet->pallet_number,
            'has_stock_location' => (bool) $pallet->stockLocation()->exists(),
            'warehouse_location' => $pallet->stockLocation?->warehouse_location,
            'box_number' => $box_number,
            'part_number' => $part_number,
            'pcs_quantity' => $pcs_quantity,
            'boxes_in_pallet' => count($scannedBoxes),
        ]);
    }

    public function getCurrentPalletData(Request $request)
    {
        $pallet_id = session('current_pallet_id');

        if (! $pallet_id) {
            session()->forget('pending_box');

            return response()->json([
                'success' => false,
                'message' => 'Tidak ada palet yang sedang aktif',
                ...$this->scanStatePayload(),
            ]);
        }

        $pallet = Pallet::with(['stockLocation'])->find($pallet_id);

        if (! $pallet) {
            session()->forget(['current_pallet_id', 'pending_box']);

            return response()->json([
                'success' => false,
                'message' => 'Palet tidak ditemukan',
                ...$this->scanStatePayload(),
            ]);
        }

        $scannedBoxes = session('scanned_boxes', []);

        $existingBoxes = $pallet->activeBoxes()
            ->select('boxes.id', 'boxes.box_number', 'boxes.part_number', 'boxes.pcs_quantity', 'boxes.qty_box', 'boxes.is_not_full')
            ->get()
            ->map(function ($box) {
                return [
                    'box_id' => $box->id,
                    'box_number' => $box->box_number,
                    'part_number' => $box->part_number,
                    'pcs_quantity' => (int) $box->pcs_quantity,
                    'qty_box' => $box->qty_box !== null ? (int) $box->qty_box : null,
                    'is_not_full' => (bool) $box->is_not_full,
                    'source' => 'existing',
                ];
            })
            ->values()
            ->all();

        $pendingBoxes = collect($scannedBoxes)
            ->map(function ($box) {
                return [
                    'box_id' => $box['box_id'] ?? null,
                    'box_number' => $box['box_number'] ?? null,
                    'part_number' => $box['part_number'] ?? null,
                    'pcs_quantity' => (int) ($box['pcs_quantity'] ?? 0),
                    'qty_box' => isset($box['qty_box']) ? (int) $box['qty_box'] : null,
                    'is_not_full' => (bool) ($box['is_not_full'] ?? false),
                    'source' => 'pending',
                ];
            })
            ->values();

        $boxesForPrint = collect($existingBoxes)
            ->concat($pendingBoxes)
            ->unique(function ($box) {
                return $box['box_id'] ?? $box['box_number'] ?? spl_object_id((object) $box);
            })
            ->values()
            ->all();

        $itemsSummary = collect($boxesForPrint)
            ->filter(fn ($box) => ! empty($box['part_number']))
            ->groupBy('part_number')
            ->map(function ($boxes, $partNumber) {
                return [
                    'part_number' => $partNumber,
                    'box_quantity' => $boxes->count(),
                    'pcs_quantity' => (int) $boxes->sum(function ($box) {
                        return (int) ($box['pcs_quantity'] ?? 0);
                    }),
                ];
            })
            ->values();

        $totalPcs = collect($boxesForPrint)->sum(function ($box) {
            return (int) ($box['pcs_quantity'] ?? 0);
        });

        return response()->json([
            'success' => true,
            ...$this->scanStatePayload(),
            'pallet' => [
                'id' => $pallet->id,
                'pallet_number' => $pallet->pallet_number,
                'source' => session('current_pallet_source', 'new'),
                'warehouse_location' => $pallet->stockLocation?->warehouse_location,
                'has_stock_location' => (bool) $pallet->stockLocation()->exists(),
                'label_url' => $pallet->labelLocationCode() !== null && $request->user()->canAccess('stock_input_print')
                    ? route('stock-pallets.label', ['pallet' => $pallet, 'from' => 'input']) : null,
                'boxes' => $scannedBoxes,
                'boxes_existing' => $existingBoxes,
                'boxes_pending' => $pendingBoxes,
                'boxes_for_print' => $boxesForPrint,
                'items' => $itemsSummary,
                'total_boxes' => count($scannedBoxes),
                'total_boxes_existing' => count($existingBoxes),
                'total_boxes_pending' => $pendingBoxes->count(),
                'total_boxes_combined' => count($boxesForPrint),
                'total_pcs' => $totalPcs,
            ],
        ]);
    }

    public function clearSession(Request $request)
    {
        // Delete empty pallet jika tidak ada boxes yang di-attach
        $pallet_id = session('current_pallet_id');
        $palletSource = session('current_pallet_source');
        if ($pallet_id) {
            $pallet = Pallet::find($pallet_id);
            if ($pallet && $pallet->boxes->isEmpty() && $palletSource === 'new') {
                StockFreeze::localTransaction(fn () => $pallet->delete());
            }
        }

        session()->forget('current_pallet_id');
        session()->forget('current_pallet_source');
        session()->forget('scanned_boxes');
        session()->forget('pending_box');

        return response()->json([
            'success' => true,
            'message' => 'Session palet berhasil dihapus',
        ]);
    }

    private function validateStoreRequest(Request $request): array
    {
        return $request->validate([
            'pallet_id' => 'required|exists:pallets,id',
            'input_date' => 'nullable|date|date_format:Y-m-d',
            'location_id' => 'nullable|integer|exists:master_locations,id,scope,domestic',
            'warehouse_location' => 'nullable|string',
        ]);
    }

    private function hasLocationInput(Request $request): bool
    {
        return (bool) $request->input('location_id');
    }

    private function getScannedBoxes(): array
    {
        return session('scanned_boxes', []);
    }

    private function attachScannedBoxes(Pallet $pallet, array $scannedBoxes): array
    {
        $boxNumbers = collect($scannedBoxes)
            ->pluck('box_number')
            ->filter()
            ->unique()
            ->values();

        $existingBoxesByNumber = $boxNumbers->isEmpty()
            ? collect()
            : Box::identityHeld()->whereIn('box_number', $boxNumbers)->lockForUpdate()->get()->keyBy('box_number');

        $attachedBoxIds = [];

        foreach ($scannedBoxes as $scannedBox) {
            $boxNumber = (string) ($scannedBox['box_number'] ?? '');
            if (! array_key_exists('expected_cycle', $scannedBox) && ! isset($scannedBox['box_id'])
                && \App\Support\BoxIdentity::lastCycle($boxNumber) > 0) {
                throw new \RuntimeException("Daftar scan ID Box {$boxNumber} dibuat sebelum pembaruan aturan. Hapus dari daftar lalu scan ulang.");
            }
            if (array_key_exists('expected_cycle', $scannedBox)) {
                \App\Support\BoxIdentity::guardSnapshot($boxNumber, (int) $scannedBox['expected_cycle']);
            }
            $box = $existingBoxesByNumber->get($boxNumber);
            if ((isset($scannedBox['box_id']) && (int) $scannedBox['box_id'] !== (int) $box?->id)
                || (array_key_exists('expected_cycle', $scannedBox)
                    && ((int) $scannedBox['expected_cycle'] !== \App\Support\BoxIdentity::lastCycle($boxNumber)
                        || (! isset($scannedBox['box_id']) && $box)))) {
                throw new \RuntimeException("Penggunaan ID Box {$boxNumber} telah berubah. Hapus dari daftar scan lalu scan ulang.");
            }
            if ($box && ((string) $box->part_number !== (string) $scannedBox['part_number']
                || (int) $box->pcs_quantity !== (int) $scannedBox['pcs_quantity'])) {
                throw new \RuntimeException("Part atau PCS box {$boxNumber} berbeda dari daftar scan. Scan ulang box.");
            }
            if ($box && (
                $box->trashed()
                || $box->is_withdrawn
                || $box->isExpiryUnavailable()
            )) {
                throw new \RuntimeException("Box {$boxNumber} sudah tidak aktif dan tidak dapat dimasukkan ulang.");
            }

            if (! $box) {
                $fixedQty = (int) ($scannedBox['qty_box'] ?? 0);
                $pcsQuantity = (int) ($scannedBox['pcs_quantity'] ?? $fixedQty);
                if (! empty($scannedBox['is_not_full']) || $fixedQty <= 0 || $pcsQuantity !== $fixedQty) {
                    throw new \RuntimeException(
                        "Box {$boxNumber} bukan full box. Ajukan melalui menu Request Box Not Full dan tunggu approval Supervisi."
                    );
                }

                $box = Box::create([
                    'box_number' => $scannedBox['box_number'],
                    'part_number' => $scannedBox['part_number'],
                    'pcs_quantity' => $scannedBox['pcs_quantity'] ?? $scannedBox['qty_box'],
                    'qr_code' => $scannedBox['box_number'].'|'.$scannedBox['part_number'].'|'.($scannedBox['pcs_quantity'] ?? $scannedBox['qty_box']),
                    'user_id' => Auth::id(),
                    'qty_box' => $scannedBox['qty_box'] ?? null,
                    'is_not_full' => false,
                    'not_full_reason' => null,
                    'assigned_delivery_order_id' => null,
                ]);

                $existingBoxesByNumber->put($boxNumber, $box);
            }

            $syncResult = $pallet->boxes()->syncWithoutDetaching([$box->id]);
            $attachedBoxIds[] = (int) $box->id;

            if (in_array($box->id, $syncResult['attached'] ?? [])) {
                $palletItem = \App\Models\PalletItem::firstOrNew([
                    'pallet_id' => $pallet->id,
                    'part_number' => $box->part_number,
                ]);
                $palletItem->box_quantity = (int) $palletItem->box_quantity + 1;
                $palletItem->pcs_quantity = (int) $palletItem->pcs_quantity + (int) $box->pcs_quantity;
                $palletItem->save();
            }
        }

        return array_values(array_unique(array_filter($attachedBoxIds)));
    }

    private function createStockInputBoxRecords(StockInput $stockInput, array $boxIds): void
    {
        $rows = collect($boxIds)
            ->map(fn ($boxId) => (int) $boxId)
            ->filter(fn ($boxId) => $boxId > 0)
            ->unique()
            ->values()
            ->map(fn ($boxId) => [
                'stock_input_id' => $stockInput->id,
                'box_id' => $boxId,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        if (empty($rows)) {
            throw new \RuntimeException('Tidak ada ID Box valid untuk disimpan ke transaksi input stok.');
        }

        DB::table('stock_input_boxes')->insert($rows);
    }

    private function resolveLocationCode(Request $request, Pallet $pallet): ?string
    {
        $locationId = $request->input('location_id');
        if (! $locationId) {
            throw new \RuntimeException('Lokasi wajib dipilih dari Master Location.');
        }

        try {
            return $this->locationAssignmentService
                ->claim((int) $locationId, (int) $pallet->id)
                ->code;
        } catch (ModelNotFoundException) {
            throw new \RuntimeException('Lokasi yang dipilih tidak ditemukan!');
        }
    }

    private function createStockLocationRecord(Pallet $pallet, ?string $locationCode): void
    {
        $masterLocationId = $locationCode
            ? MasterLocation::where('code', $locationCode)->value('id')
            : null;

        if ($masterLocationId) {
            $this->locationAssignmentService->assign($masterLocationId, $pallet);
            return;
        }

        StockLocation::updateOrCreate(
            ['pallet_id' => $pallet->id],
            [
                'master_location_id' => null,
                'warehouse_location' => $locationCode ?? 'Unknown',
                'stored_at' => now(),
            ]
        );
    }

    private function syncPalletItemsWithActiveBoxes(Pallet $pallet): void
    {
        // Removed. PalletItem updates are now handled incrementally in attachScannedBoxes
        // to prevent wiping out Legacy Stock (stock without physical boxes).
    }

    private function createStockInputRecord(Pallet $pallet, array $attachedBoxIds, ?string $locationCode): StockInput
    {
        $attachedBoxes = Box::query()
            ->whereIn('id', $attachedBoxIds)
            ->get(['id', 'part_number', 'pcs_quantity', 'created_at']);

        if ($attachedBoxes->isEmpty()) {
            throw new \RuntimeException('Tidak ada box transaksi valid untuk membuat stock input.');
        }

        $totalPcs = (int) $attachedBoxes->sum('pcs_quantity');
        $partNumbers = $attachedBoxes
            ->pluck('part_number')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        $palletItem = ! empty($partNumbers)
            ? $pallet->items()->whereIn('part_number', $partNumbers)->orderBy('id')->first()
            : null;

        return StockInput::create([
            'pallet_id' => $pallet->id,
            'pallet_item_id' => $palletItem?->id,
            'user_id' => Auth::id(),
            'warehouse_location' => $locationCode ?? 'Unknown',
            'pcs_quantity' => $totalPcs,
            'box_quantity' => $attachedBoxes->count(),
            'stored_at' => $attachedBoxes->min('created_at') ?? now(),
            'part_numbers' => $partNumbers,
        ]);
    }

    private function clearStockInputSession(): void
    {
        session()->forget('scanned_boxes');
        session()->forget('current_pallet_id');
        session()->forget('current_pallet_source');
        session()->forget('pending_box');
    }

    public function store(Request $request)
    {
        $validated = $this->validateStoreRequest($request);

        $activePalletId = (int) session('current_pallet_id', 0);
        if ($activePalletId <= 0 || $activePalletId !== (int) $validated['pallet_id']) {
            return response()->json([
                'success' => false,
                'message' => 'Pallet aktif tidak sesuai dengan request. Muat ulang halaman lalu coba lagi.',
            ], 422);
        }

        DB::beginTransaction(); // Start transaction to ensure data integrity

        try {
            StockFreeze::assertWritable('domestic');

            $pallet = Pallet::with(['items', 'stockLocation'])
                ->lockForUpdate()
                ->findOrFail($validated['pallet_id']);

            $blockingBox = $this->palletDeliveryLockService->blockingBoxForPallets([(int) $pallet->id], true);
            if ($blockingBox) {
                throw new \RuntimeException('Pallet tidak dapat diubah karena box '.$blockingBox->box_number.' sedang dalam proses delivery aktif.');
            }

            // Verify pallet has items (scanned QR) (INI KHUSUS UNTUK FLOW SCAN QR BARU - JIKA KITA PAKAI LOGIC DI BAWAH, LOGIC INI MUNGKIN PERLU DISESUAIKAN)
            // KARENA SAAT INI ITEM BELUM DI ATTACH KE PALLET (MASIH DI SESSION)
            // TAPI DI KODE SEBELUMNYA `items` RELASI KE `PalletItems` SUDAH DIBUAT SAAT SCAN? TIDAK, SAAT SCAN HANYA SESSION.

            // LOGIC KOREKSI: Relasi items (PalletItems) baru dibuat di bawah, jadi pengecekan valid disini harusnya check Session.

            // Get scanned boxes dari session
            $scannedBoxes = $this->getScannedBoxes();

            if (empty($scannedBoxes)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Tidak ada box yang ter-scan',
                ], 400);
            }

            foreach ($scannedBoxes as $scannedBox) {
                $boxNumber = (string) ($scannedBox['box_number'] ?? '');
                if (! preg_match('/^\d{8}$/', $boxNumber)) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'ID Box harus 8 angka.',
                    ], 422);
                }
            }

            $hasLocationInput = $this->hasLocationInput($request);
            $hasExistingLocation = (bool) $pallet->stockLocation;
            $currentPalletSource = (string) session('current_pallet_source', 'new');

            if ($currentPalletSource === 'existing' && $hasExistingLocation && $hasLocationInput) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Pallet existing tidak boleh mengganti lokasi dari proses input ini.',
                ], 422);
            }

            if (! $hasLocationInput && ! $hasExistingLocation) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Lokasi penyimpanan harus diisi untuk pallet baru.',
                ], 422);
            }

            // Attach boxes ke palet sekarang (saat user klik Save)
            $attachedBoxIds = $this->attachScannedBoxes($pallet, $scannedBoxes);

            // Update created_at untuk box dan pallet jika user input tanggal
            if (! empty($validated['input_date'])) {
                $inputDate = \Carbon\Carbon::createFromFormat('Y-m-d', $validated['input_date'])->startOfDay();

                // Update created_at untuk semua boxes yang baru di-attach
                if (! empty($attachedBoxIds)) {
                    Box::whereIn('id', $attachedBoxIds)->update([
                        'created_at' => $inputDate,
                        'updated_at' => now(),
                    ]);
                }

                // Update created_at untuk pallet
                $pallet->update([
                    'created_at' => $inputDate,
                    'updated_at' => now(),
                ]);
            }

            // Removed to preserve legacy stock. Updates are done incrementally in attachScannedBoxes.
            // $this->syncPalletItemsWithActiveBoxes($pallet);

            // Simpan lokasi bila pallet belum punya lokasi, atau gunakan lokasi existing
            $locationCode = $pallet->stockLocation?->warehouse_location;
            if ($hasLocationInput) {
                $locationCode = $this->resolveLocationCode($request, $pallet);
                if (! $hasExistingLocation) {
                    $this->createStockLocationRecord($pallet, $locationCode);
                }
            }

            // Create StockInput record for audit
            $stockInput = $this->createStockInputRecord($pallet, $attachedBoxIds, $locationCode);

            // Persist exact box mapping per stock input transaction for 100% audit accuracy.
            $this->createStockInputBoxRecords($stockInput, $attachedBoxIds);

            // Log audit trail
            AuditService::logStockInput($stockInput, 'created');

            // Clear session data
            $this->clearStockInputSession();

            $canPrint = $request->user()->canAccess('stock_input_print');
            DB::commit(); // Commit transaction

            if ($canPrint) {
                $request->session()->flash('stock_input_saved_pallet', [
                    'id' => $pallet->id,
                    'number' => $pallet->pallet_number,
                    'location' => $locationCode,
                ]);
            }

            return response()->json([
                'message' => 'Stok berhasil disimpan!',
                'stock_input_id' => $stockInput->id,
                'warehouse_location' => $locationCode,
                'box_ids' => $attachedBoxIds,
            ], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (\RuntimeException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (QueryException $e) {
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error('Stock Input DB Error: '.$e->getMessage());

            $message = $this->isDuplicateKeyException($e)
                ? 'Terjadi bentrok data lokasi atau palet. Lokasi mungkin sudah ditempati atau sedang digunakan. Silakan muat ulang halaman.'
                : 'Terjadi kesalahan pada database saat menyimpan stok.';

            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            // Log the error for debugging
            \Illuminate\Support\Facades\Log::error('Stock Input Error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menyimpan data. Data belum disimpan. Silakan coba lagi.',
            ], 500);
        }
    }
}
