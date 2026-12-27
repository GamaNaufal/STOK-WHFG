<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportFulfillmentBox;
use App\Models\ExportMasterLocation;
use App\Models\ExportPalletLocationReservation;
use App\Models\ExportPalletPlan;
use App\Models\ExportPlannedPallet;
use App\Models\ExportStockBox;
use App\Models\ExportStockMovement;
use App\Models\ExportStockPallet;
use App\Models\PartSetting;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExportStockReceivingService
{
    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }

    public function part(string $number, bool $lock = false): PartSetting
    {
        $query = PartSetting::where('part_number', $number);
        $part = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! $part || $part->part_number !== $number) {
            $this->fail('part_number', 'Nomor part belum terdaftar pada master bersama.');
        }
        if ($part->qty_box < 1) {
            $this->fail('part_number', 'PCS per box pada master bersama belum valid.');
        }

        return $part;
    }

    /** The legacy allocation argument is retained for existing callers. Allocation happens after placement. */
    public function receive(array $data, User $actor, bool $allocate = false, ?\DateTimeInterface $receivedAt = null): ExportStockBox
    {
        return app(ExportInventoryService::class)->transaction(function () use ($data, $actor, $receivedAt) {
            $replay = ExportStockBox::withTrashed()->where('receive_token', $data['receive_token'])->first();
            if ($replay) {
                if ($replay->box_number !== $data['box_number'] || $replay->part_number !== $data['part_number']
                    || (int) $replay->received_by !== $actor->id) {
                    $this->fail('receive_token', 'Permintaan penerimaan sudah dipakai untuk data lain.');
                }
                if (array_key_exists('customer_id', $data)) {
                    $receipt = \App\Models\AuditLog::where('type', 'export_stock_receipt')->where('model', 'ExportStockBox')->where('model_id', $replay->id)->oldest('id')->first();
                    $originalCustomer = $receipt?->getNewValuesArray()['customer_id'] ?? null;
                    if (($originalCustomer ? (int) $originalCustomer : null) !== (! empty($data['customer_id']) ? (int) $data['customer_id'] : null)) {
                        $this->fail('receive_token', 'Customer penerimaan berbeda dari permintaan yang sudah tersimpan.');
                    }
                }

                return $replay;
            }
            app(ExportPickingService::class)->assertReceiptAllowed($data['box_number']);
            if (\App\Models\ExportNotFullRequest::pending()->where('box_number', $data['box_number'])->exists()) {
                $this->fail('box_number', 'ID ini menunggu persetujuan Box Not Full. Tinjau pengajuan untuk memproses penempatan.');
            }
            if (\App\Support\BoxIdentity::unavailable($data['box_number'])) {
                $this->fail('box_number', 'ID Box sudah tercatat pada box atau proses aktif di lokal/ekspor.');
            }
            $part = $this->part($data['part_number'], true);
            if (isset($data['expected_pcs_quantity']) && (int) $data['expected_pcs_quantity'] !== (int) $part->qty_box) {
                $this->fail('batch', 'Kapasitas part '.$part->part_number.' berubah setelah scan. Hapus baris tersebut dan scan ulang sebelum memproses.');
            }
            $box = ExportStockBox::create([
                'box_number' => $data['box_number'], 'part_setting_id' => $part->id, 'part_number' => $part->part_number,
                'pcs_quantity' => $part->qty_box, 'standard_pcs_quantity' => $part->qty_box, 'receipt_pcs_quantity' => $part->qty_box, 'state' => 'received', 'revision' => 1,
                'receive_token' => $data['receive_token'], 'first_received_at' => $receivedAt ?? now(), 'received_by' => $actor->id,
            ]);
            if (! empty($data['customer_id'])) {
                app(ExportCustomerReservationService::class)->assertWrites();
                app(ExportCustomerReservationService::class)->attach($box, (int) $data['customer_id'], $actor, 'Reservasi customer saat penerimaan box.');
            }
            AuditService::record('export_stock_receipt', 'received', 'ExportStockBox', $box->id, $actor->id,
                [], $box->only(['box_number', 'identity_cycle', 'part_setting_id', 'part_number', 'pcs_quantity', 'state', 'first_received_at'])
                    + ['customer_id' => ! empty($data['customer_id']) ? (int) $data['customer_id'] : null],
                'Box baru diterima untuk ekspor, menunggu konfirmasi penempatan.');
            return $box->fresh();
        });
    }

    /** Record the validated draft at one effective timestamp. */
    public function receiveMany(array $rows, User $actor, \DateTimeInterface $receivedAt): \Illuminate\Database\Eloquent\Collection
    {
        return app(ExportInventoryService::class)->transaction(function () use ($rows, $actor, $receivedAt) {
            $boxes = new \Illuminate\Database\Eloquent\Collection;
            foreach ($rows as $row) {
                $boxes->push($this->receive($row, $actor, false, $receivedAt));
            }
            return $boxes;
        });
    }

    private function palletAt(ExportMasterLocation $location, User $actor, ?int $plannedId, bool $allowExisting, ?int $boxLimit = null): ExportStockPallet
    {
        if ($location->current_pallet_id || $location->stockLocations()->exists()) {
            $this->fail('location_id', 'Lokasi tidak tersedia untuk stok ekspor.');
        }
        $physical = ExportStockPallet::where('master_location_id', $location->id)->whereNull('retired_at')->lockForUpdate()->first();
        if ($physical) {
            if (! $allowExisting || ($plannedId !== null && (int) $physical->export_planned_pallet_id !== $plannedId)) {
                $this->fail('location_id', 'Lokasi sudah ditempati pallet ekspor lain. Pilih pallet yang tersedia.');
            }

            return $physical;
        }
        if ($location->is_occupied) {
            $this->fail('location_id', 'Lokasi tercatat terisi. Periksa penempatan sebelum melanjutkan.');
        }

        return ExportStockPallet::create(['master_location_id' => $location->id, 'initial_location_id' => $location->id,
            'location_code' => $location->code, 'export_planned_pallet_id' => $plannedId, 'box_limit' => $boxLimit, 'created_by' => $actor->id]);
    }

    public function place(int $boxId, array $data, User $actor, array $reusableLocations = [], bool $allowExpiredReturn = false): ExportStockBox
    {
        return app(ExportInventoryService::class)->transaction(function () use ($boxId, $data, $actor, $reusableLocations, $allowExpiredReturn) {
            app(ExportSparePlacementPolicy::class)->assertPlacements([['id' => $boxId] + $data]);

            $stockedParts = [];
            $box = $this->placeValidated($boxId, $data, $actor, $reusableLocations, $allowExpiredReturn, stockedParts: $stockedParts);
            if ($stockedParts) {
                app(ExportStockAllocationService::class)->allocate($actor, array_keys($stockedParts));
            }

            return $box->refresh();
        });
    }

    private function placeValidated(int $boxId, array $data, User $actor, array $reusableLocations, bool $allowExpiredReturn, ?string $activityReference = null, array &$stockedParts = [], bool $receiptOnly = false, ?array $batchMove = null, bool $queuedReturn = false): ExportStockBox
    {
        return app(ExportInventoryService::class)->transaction(function () use ($boxId, $data, $actor, $reusableLocations, $allowExpiredReturn, $activityReference, &$stockedParts, $receiptOnly, $batchMove, $queuedReturn) {
            $locationId = ! empty($data['location_id']) ? (int) $data['location_id'] : null;
            $palletId = ! empty($data['pallet_id']) ? (int) $data['pallet_id'] : null;
            $boxLimit = (int) ($data['box_limit'] ?? 0) ?: null;
            if ($boxLimit !== null && (! $locationId || $palletId)) {
                $this->fail('box_limit', 'Batas box hanya bisa ditetapkan saat membuat pallet cadangan di lokasi kosong.');
            }
            $request = [$boxId, (int) $data['revision'], $locationId, $palletId];
            if ($boxLimit !== null) {
                $request[] = $boxLimit;
            }
            $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
            $replay = ExportStockMovement::where('request_token', $data['request_token'])->first();
            if ($replay) {
                if ($replay->request_hash !== $hash || (int) $replay->placed_by !== $actor->id) {
                    $this->fail('request_token', 'Konfirmasi ini sudah dipakai untuk data lain.');
                }

                return ExportStockBox::findOrFail($boxId);
            }
            $box = ExportStockBox::with(['currentPallet', 'fulfillment.allocationNotice', 'fulfillment.plannedItem.pallet'])->findOrFail($boxId);
            $commitment = $box->fulfillment;
            if ($receiptOnly && $commitment) {
                $this->fail('allocation', 'Buka Antrean Penempatan di Delivery Schedule Ekspor untuk box yang sudah dialokasikan.');
            }
            if ($commitment) app(ExportCustomerStockPolicy::class)->assertCommitment($commitment);
            $planned = $commitment?->plannedItem->pallet;
            if ($commitment?->awaitsQueueAcknowledgment()) {
                $this->fail('allocation', 'Tinjau hasil stok FIFO pada perencanaan pallet dan klik Oke sebelum menempatkan box ini.');
            }
            if ($planned) {
                $plan = ExportPalletPlan::findOrFail($planned->export_pallet_plan_id);
                $delivery = ExportDeliveryPlan::whereKey($plan->export_delivery_plan_id)->lockForUpdate()->first();
                $plan = ExportPalletPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
                if (! $delivery || ! $planned->isConfirmedFor($delivery, $plan)) {
                    $this->fail('allocation', 'Perencanaan tujuan sedang berubah. Periksa pemenuhan sebelum menempatkan box.');
                }
            }
            $box = ExportStockBox::whereKey($boxId)->lockForUpdate()->firstOrFail();
            if (! $queuedReturn && $box->pendingReturn()->exists()) {
                $this->fail('box', 'Selesaikan box dari Antrean Pengembalian di Delivery Schedule Ekspor.');
            }
            if (! $allowExpiredReturn) {
                $box->assertEligible();
            }
            if ($box->revision !== (int) $data['revision']) {
                $this->fail('revision', 'Data penempatan box sudah berubah. Muat ulang dan ikuti tujuan terbaru.');
            }
            if (! in_array($box->state, ['received', 'stored'], true)) {
                $this->fail('box', 'Box tidak tersedia untuk penempatan.');
            }
            $source = $box->current_pallet_id ? ExportStockPallet::findOrFail($box->current_pallet_id) : null;
            app(ExportFulfillmentCompletionService::class)->assertPalletUnlocked($source);
            if ($planned?->ready_at) {
                $this->fail('box', 'Pallet sudah siap. Buka revisi pallet melalui pemenuhan permintaan.');
            }
            if (($box->state === 'stored' && ! $source) || ($box->state === 'received' && $source)) {
                $this->fail('box', 'Status penerimaan dan lokasi fisik box tidak konsisten.');
            }
            if ($batchMove && ! $source) {
                $this->fail('box', 'Box harus sudah berada pada pallet fisik.');
            }
            app(ExportPickingService::class)->assertCanPlace($box, $commitment, $actor);
            $selected = null;
            if ($planned) {
                if ($locationId || $palletId) {
                    $this->fail('location_id', 'Box sudah direservasi. Ikuti lokasi pallet yang ditentukan sistem.');
                }
                if ($commitment->placed_at) {
                    $this->fail('box', 'Penempatan box ini sudah dikonfirmasi.');
                }
                if ($commitment->box_number !== $box->box_number || (int) $commitment->plannedItem->part_setting_id !== (int) $box->part_setting_id
                    || (int) $commitment->part_setting_id !== (int) $box->part_setting_id || $commitment->pcs_quantity !== $box->pcs_quantity
                    || (int) $planned->items()->whereKey($commitment->export_planned_pallet_item_id)->value('pcs_per_box') !== $box->pcs_quantity) {
                    $this->fail('allocation', 'Part atau PCS box tidak sesuai dengan reservasi.');
                }
                $locationId = $planned->master_location_id;
            } else {
                if ((! $locationId && ! $palletId) || ($locationId && $palletId)) {
                    $this->fail('location_id', 'Pilih satu lokasi kosong atau satu pallet ekspor yang sudah ada.');
                }
                // Only reuse a physical pallet created/verified within this bulk confirmation.
                if ($locationId && isset($reusableLocations[$locationId])) {
                    $palletId = $reusableLocations[$locationId];
                }
                $selected = $palletId ? ExportStockPallet::whereKey($palletId)->whereNull('retired_at')->first() : null;
                if ($palletId && (! $selected || ! $selected->master_location_id)) {
                    $this->fail('pallet_id', 'Pallet ekspor tidak tersedia.');
                }
                if ($locationId && $selected && $selected->box_limit !== $boxLimit) {
                    $this->fail('box_limit', 'Gunakan satu batas box untuk seluruh kelompok yang menuju lokasi yang sama.');
                }
                $locationId ??= $selected->master_location_id;
            }
            $locations = ExportMasterLocation::whereIn('id', array_filter([$locationId, $source?->master_location_id]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $location = $locations->get($locationId);
            if (! $location) {
                $this->fail('location_id', 'Pilih lokasi dari master ekspor.');
            }
            $claim = ExportPalletLocationReservation::where('master_location_id', $location->id)->lockForUpdate()->first();
            if ($planned) {
                if (! $claim || $claim->export_planned_pallet_id !== $planned->id || $claim->export_pallet_plan_id !== $plan->id) {
                    $this->fail('allocation', 'Reservasi lokasi pallet tujuan sudah berubah. Muat ulang.');
                }
                $target = $this->palletAt($location, $actor, $planned->id, true);
            } else {
                if (! $palletId && $claim) {
                    $this->fail('location_id', 'Lokasi sedang direservasi. Pilih lokasi kosong atau pallet ekspor existing.');
                }
                $target = $this->palletAt($location, $actor, $selected?->export_planned_pallet_id, (bool) $selected, $boxLimit);
                if ($selected && $target->id !== $selected->id) {
                    $this->fail('pallet_id', 'Lokasi pallet sudah berubah. Pilih ulang.');
                }
                if ($claim && (int) $target->export_planned_pallet_id !== $claim->export_planned_pallet_id) {
                    $this->fail('pallet_id', 'Pallet tidak sesuai dengan reservasi lokasi.');
                }
                if ($source?->id === $target->id) {
                    $this->fail('pallet_id', 'Box sudah berada pada pallet ini.');
                }
            }
            if ($source && (! $source->master_location_id || $source->retired_at || ! $locations->has($source->master_location_id)
                || $locations->get($source->master_location_id)->current_pallet_id
                || $locations->get($source->master_location_id)->stockLocations()->exists())) {
                $this->fail('box', 'Lokasi asal box tidak konsisten. Periksa stok ekspor.');
            }
            $moment = now();
            app(ExportFulfillmentCompletionService::class)->assertPalletUnlocked($target);
            if ($source?->id !== $target->id) {
                $target->assertSpaceForIncomingBox();
            }
            ExportStockMovement::create(['export_stock_box_id' => $box->id, 'request_token' => $data['request_token'],
                'request_hash' => $hash, 'from_pallet_id' => $source?->id, 'to_pallet_id' => $target->id,
                'export_fulfillment_box_id' => $commitment?->id, 'from_location_code' => $source?->location_code,
                'to_location_code' => $target->location_code, 'placed_by' => $actor->id, 'placed_at' => $moment]);
            $before = $box->only(['current_pallet_id', 'state', 'revision']);
            $box->update(['current_pallet_id' => $target->id, 'state' => 'stored', 'revision' => $box->revision + 1,
                'stored_at' => $moment, 'stored_by' => $actor->id]);
            $location->update(['is_occupied' => true]);
            if ($commitment) {
                $commitment->update(['merge_pending_verification' => false, 'verification_token' => null,
                    'placed_at' => $moment, 'placed_by' => $actor->id, 'placed_location_id' => $location->id]);
            }
            if ($source && $source->id !== $target->id && ! $source->boxes()->exists()) {
                $sourceLocation = $locations->get($source->master_location_id);
                $sourcePlannedId = $source->export_planned_pallet_id;
                $source->update(['master_location_id' => null, 'export_planned_pallet_id' => null, 'retired_at' => $moment]);
                $sourceLocation->update(['is_occupied' => false]);
                if ($queuedReturn && $sourcePlannedId && ! ExportPlannedPallet::whereKey($sourcePlannedId)
                    ->where(fn ($pallet) => $pallet->whereNotNull('confirmed_at')->orWhere('revision_open', true))->exists()) {
                    ExportPalletLocationReservation::where('master_location_id', $sourceLocation->id)
                        ->where('export_planned_pallet_id', $sourcePlannedId)->delete();
                }
            }
            app(ExportPickingService::class)->requireForSource($target->id);
            $audit = $box->only(['current_pallet_id', 'state', 'revision', 'part_number', 'pcs_quantity', 'identity_cycle']) + [
                    'from_pallet' => $source?->number, 'to_pallet' => $target->number,
                    'box_number' => $box->box_number, 'from_location' => $source?->location_code,
                    'to_location' => $location->code, 'fulfillment_id' => $commitment?->id,
                    'first_received_at' => $box->first_received_at->toDateTimeString(), 'pallet_box_limit' => $target->spareBoxLimit(),
            ];
            if ($activityReference !== null) {
                $audit['activity_reference'] = $activityReference;
            }
            if ($batchMove) {
                StockBoxMoveBatch::recordMove('ExportStockBox', $box->id, [
                    'number' => $box->box_number, 'part' => $box->part_number, 'pcs' => $box->pcs_quantity,
                    'source_released' => $source->retired_at !== null,
                    'source' => ['label' => $source->number, 'location' => $source->location_code],
                ], ['label' => $target->number, 'location' => $target->location_code] + $batchMove, $activityReference, $actor);
            } else {
                AuditService::record('export_stock_placement', 'placed', 'ExportStockBox', $box->id, $actor->id,
                    $before, $audit, 'Penempatan fisik box ekspor dikonfirmasi.');
            }
            if (! $commitment && $before['state'] === 'received') {
                $stockedParts[(int) $box->part_setting_id] = true;
            }

            return $box->fresh();
        });
    }

    /** Called inside the return confirmation transaction. */
    public function placeReturnedBoxes(\Illuminate\Support\Collection $rows, array $destination, User $actor): void
    {
        $reusable = [];
        $reference = (string) Str::uuid();
        foreach ($rows as $row) {
            $box = $this->placeValidated($row->export_stock_box_id,
                $destination + ['revision' => $row->box->revision, 'request_token' => (string) Str::uuid()],
                $actor, $reusable, true, $reference, queuedReturn: true);
            if (isset($destination['location_id'])) {
                $reusable[$destination['location_id']] = $box->current_pallet_id;
            }
            $row->delete();
        }
    }

    /** Move physically stored spare boxes after the admin review is revalidated under the inventory mutex. */
    public function moveStoredBatch(array $rows, array $destination, string $reference, User $actor): void
    {
        $destination['after_count'] = $destination['count'] + count($rows);
        foreach ($rows as $row) {
            $this->placeValidated($row['id'], ['revision' => $row['version'], 'pallet_id' => $destination['id'],
                'request_token' => (string) Str::uuid()], $actor, [], false, $reference, receiptOnly: true, batchMove: $destination);
        }
    }

    /** @return array<int, int> Location IDs mapped to the pallets created for them. */
    public function placeMany(array $rows, User $actor, bool $receiptOnly = false): array
    {
        return app(ExportInventoryService::class)->transaction(function () use ($rows, $actor, $receiptOnly) {
            // Evaluate the whole receipt before mutating it. Overflow remains a
            // choice for this confirmation, including after its first box moves.
            app(ExportSparePlacementPolicy::class)->assertPlacements($rows);
            $reusable = [];
            $stockedParts = [];
            $activityReference = (string) Str::uuid();
            foreach ($rows as $row) {
                $this->placeValidated((int) $row['id'], $row, $actor, $reusable, false, $activityReference, $stockedParts, $receiptOnly);
                if (! empty($row['location_id'])) {
                    $movement = ExportStockMovement::where('request_token', $row['request_token'])->firstOrFail();
                    $pallet = ExportStockPallet::findOrFail($movement->to_pallet_id);
                    if (! $pallet->retired_at && (int) $pallet->master_location_id === (int) $row['location_id']) {
                        $reusable[(int) $row['location_id']] = $pallet->id;
                    }
                }
            }
            if ($stockedParts) {
                app(ExportStockAllocationService::class)->allocate($actor, array_keys($stockedParts));
            }

            return $reusable;
        });
    }
}
