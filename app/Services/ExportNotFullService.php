<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportDeliveryPlanItem;
use App\Models\ExportDeliveryRevision;
use App\Models\ExportFulfillmentBox;
use App\Models\ExportNotFullRequest;
use App\Models\ExportPalletPlan;
use App\Models\ExportPickingIssue;
use App\Models\ExportPlannedPallet;
use App\Models\ExportPlannedPalletItem;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\User;
use App\Support\BoxIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExportNotFullService
{
    public function canSubmit(User $actor): bool
    {
        return in_array($actor->role, ['admin', 'admin_warehouse'], true) && $actor->canAccess('not_full_request');
    }

    public function canDecide(User $actor): bool
    {
        return in_array($actor->role, ['admin', 'supervisi'], true) && $actor->canAccess('not_full_approval');
    }

    public function availablePallets(): Builder
    {
        return ExportPlannedPallet::confirmedForPlacement()->whereNull('ready_at')->whereNotNull('master_location_id')
            ->whereNotIn('id', ExportDeliveryRevision::heldPalletIds())
            ->whereExists(fn ($claim) => $claim->selectRaw('1')->from('export_pallet_location_reservations as claim')
                ->whereColumn('claim.export_planned_pallet_id', 'export_planned_pallets.id')
                ->whereColumn('claim.export_pallet_plan_id', 'export_planned_pallets.export_pallet_plan_id')
                ->whereColumn('claim.master_location_id', 'export_planned_pallets.master_location_id'));
    }

    public function assertNoPending(int $deliveryId): void
    {
        if (ExportNotFullRequest::pending()->where('export_delivery_plan_id', $deliveryId)->exists()) {
            $this->fail('delivery_id', 'Selesaikan persetujuan Box Not Full untuk RD ini sebelum melanjutkan.');
        }
    }

    public function submit(array $data, User $actor): ExportNotFullRequest
    {
        abort_unless($this->canSubmit($actor), 403);
        if (! in_array($data['request_type'], ['supplement', 'additional'], true)) {
            $this->fail('request_type', 'Pilih Pelengkap atau Tambahan Order.');
        }

        return app(ExportInventoryService::class)->transaction(function () use ($data, $actor) {
            [$delivery, , $pallet] = $this->destination((int) $data['delivery_id'], (int) $data['pallet_id']);
            $part = app(ExportStockReceivingService::class)->part($data['part_number'], true);
            $item = $delivery->items()->where('part_setting_id', $part->id)->first();
            $standard = $item?->pcs_per_box ?? (int) $part->qty_box;
            $pcs = (int) $data['pcs_quantity'];
            if ($standard < 2) {
                $this->fail('part_number', 'Kapasitas part ini hanya satu PCS per box.');
            }
            if ($pcs < 1 || $pcs >= $standard) {
                $this->fail('pcs_quantity', 'PCS aktual harus antara 1 dan '.($standard - 1).' untuk part ini.');
            }

            $allocation = $data['request_type'] === 'supplement'
                ? $this->supplement($pallet, $item, $pcs)
                : null;
            $snapshot = [
                'plan_code' => $delivery->plan_code,
                'pallet_number' => $pallet->position, 'location_id' => (int) $pallet->master_location_id,
                'location_code' => $pallet->location_code, 'customer_name' => $delivery->customer_name,
                'customer_id' => app(ExportCustomerStockPolicy::class)->customerId($delivery),
            ];
            $this->assertBoxNumber($data['box_number']);
            $request = ExportNotFullRequest::create([
                'request_type' => $data['request_type'], 'box_number' => $data['box_number'],
                'export_delivery_plan_id' => $delivery->id, 'export_delivery_plan_item_id' => $item?->id,
                'export_planned_pallet_id' => $pallet->id, 'export_planned_pallet_item_id' => $allocation?->id,
                'part_setting_id' => $part->id, 'part_number' => $part->part_number, 'pcs_quantity' => $pcs,
                'fixed_qty' => $standard, 'status' => 'pending', 'revision' => 1, 'requested_by' => $actor->id,
                'notes' => $data['notes'], 'preparation' => $snapshot,
            ]);
            $this->audit($request, 'created', $actor, [], 'Pengajuan manual Box Not Full Ekspor menunggu persetujuan.');

            return $request;
        });
    }

    public function approve(int $id, array $data, User $actor): void
    {
        abort_unless($this->canDecide($actor), 403);
        app(ExportInventoryService::class)->transaction(function () use ($id, $data, $actor) {
            $request = ExportNotFullRequest::lockForUpdate()->findOrFail($id);
            if ($request->status === 'approved' && $request->request_type !== null && $request->revision === (int) $data['revision'] + 1) {
                return;
            }
            $this->assertPending($request, (int) $data['revision']);
            if (! in_array($data['physical_confirmed'] ?? null, [true, 1, '1', 'on', 'yes', 'true'], true)) {
                $this->fail('physical_confirmed', 'Konfirmasikan box sudah berada secara fisik di pallet tujuan.');
            }

            [$delivery, $plan, $pallet] = $this->destination((int) $request->export_delivery_plan_id, (int) $request->export_planned_pallet_id);
            $snapshot = $request->preparation;
            $customerId = app(ExportCustomerStockPolicy::class)->customerId($delivery);
            if ((int) $pallet->master_location_id !== $snapshot['location_id'] || $pallet->position !== $snapshot['pallet_number']
                || $pallet->location_code !== $snapshot['location_code']
                || $delivery->customer_name !== $snapshot['customer_name'] || $customerId !== $snapshot['customer_id']) {
                $this->fail('pallet_id', 'Pallet, lokasi, atau customer RD berubah. Tolak pengajuan ini dan ajukan ulang dengan tujuan terbaru.');
            }

            $part = app(ExportStockReceivingService::class)->part($request->part_number, true);
            $item = $delivery->items()->where('part_setting_id', $request->part_setting_id)->first();
            if ((int) $part->id !== (int) $request->part_setting_id
                || ($item?->pcs_per_box ?? (int) $part->qty_box) !== $request->fixed_qty) {
                $this->fail('part_number', 'Part atau kapasitas RD berubah. Ajukan ulang sesuai data terbaru.');
            }
            $this->assertBoxNumber($request->box_number, $request->id);

            $before = $request->toArray();
            if ($request->request_type === 'supplement') {
                $target = $this->supplement($pallet, $item, $request->pcs_quantity, $request->id);
                if ($target->id !== (int) $request->export_planned_pallet_item_id) {
                    $this->fail('pallet_id', 'Alokasi Box Not Full berubah. Ajukan ulang untuk alokasi terbaru.');
                }
            } else {
                [$item, $target] = $this->addToOrder($request, $delivery, $plan, $pallet, $item, $actor);
            }
            $box = ExportStockBox::create([
                'box_number' => $request->box_number, 'part_setting_id' => $request->part_setting_id,
                'part_number' => $request->part_number, 'pcs_quantity' => $request->pcs_quantity,
                'standard_pcs_quantity' => $request->fixed_qty, 'receipt_pcs_quantity' => $request->pcs_quantity,
                'origin' => 'external', 'is_not_full' => true, 'state' => 'received', 'revision' => 1,
                'receive_token' => (string) Str::uuid(), 'first_received_at' => now(), 'received_by' => $actor->id,
            ]);
            if ($customerId !== null) {
                app(ExportCustomerReservationService::class)->attach($box, $customerId, $actor, 'Box Not Full diajukan khusus untuk RD tujuan.', allowInactive: true);
            }
            ExportFulfillmentBox::create([
                'export_stock_box_id' => $box->id, 'box_number' => $box->box_number,
                'export_planned_pallet_item_id' => $target->id, 'part_setting_id' => $request->part_setting_id,
                'pcs_quantity' => $box->pcs_quantity, 'first_received_at' => $box->first_received_at,
                'reserved_at' => now(), 'reserved_by' => $actor->id,
            ]);
            app(ExportStockReceivingService::class)->place($box->id, ['revision' => 1, 'request_token' => (string) Str::uuid()], $actor);
            $request->update([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(),
                'export_delivery_plan_item_id' => $item->id, 'export_planned_pallet_item_id' => $target->id,
                'export_stock_box_id' => $box->id, 'revision' => $request->revision + 1,
            ]);
            $this->audit($request, 'approved', $actor, $before, 'Box Not Full disetujui dan penempatannya dicatat langsung ke pallet RD.');
            app(DeliveryAnnouncementService::class)->sync($delivery);
            app(ExportStockAllocationService::class)->allocate($actor);
        });
    }

    public function reject(int $id, array $data, User $actor): void
    {
        abort_unless($this->canDecide($actor), 403);
        app(ExportInventoryService::class)->transaction(function () use ($id, $data, $actor) {
            $request = ExportNotFullRequest::lockForUpdate()->findOrFail($id);
            $this->assertPending($request, (int) $data['revision']);
            $before = $request->toArray();
            $request->update([
                'status' => 'rejected', 'decision_notes' => $data['reason'], 'revision' => $request->revision + 1,
                'approved_by' => $actor->id, 'approved_at' => now(),
            ]);
            $this->audit($request, 'rejected', $actor, $before, 'Pengajuan Box Not Full Ekspor ditolak.');
            app(ExportStockAllocationService::class)->allocate($actor, [(int) $request->part_setting_id]);
        });
    }

    public function cancelPending(int $deliveryId, User $actor): void
    {
        foreach (ExportNotFullRequest::pending()->where('export_delivery_plan_id', $deliveryId)->get() as $request) {
            $before = $request->toArray();
            $request->update(['status' => 'cancelled', 'revision' => $request->revision + 1,
                'decision_notes' => 'RD dibatalkan atau diarsipkan.']);
            $this->audit($request, 'cancelled', $actor, $before, 'Pengajuan Box Not Full dibatalkan karena RD ditutup.');
        }
    }

    private function destination(int $deliveryId, int $palletId): array
    {
        $delivery = ExportDeliveryPlan::whereKey($deliveryId)->where('status', 'draft')->lockForUpdate()->first();
        $plan = $delivery?->palletPlan()->lockForUpdate()->first();
        $pallet = $plan ? $this->availablePallets()->where('export_pallet_plan_id', $plan->id)->whereKey($palletId)->lockForUpdate()->first() : null;
        if (! $pallet) {
            $this->fail('pallet_id', 'Pilih pallet terkonfirmasi milik RD yang masih aktif dan belum berstatus siap.');
        }
        ExportDeliveryRevision::assertDeliveryAvailable($deliveryId);
        app(ExportPalletReturnService::class)->assertClear($deliveryId);

        if (ExportFulfillmentBox::whereHas('plannedItem.pallet', fn ($row) => $row->where('export_pallet_plan_id', $plan->id))
            ->whereNull('placed_at')->where(fn ($row) => $row->whereNotNull('picking_started_at')
                ->orWhereNotNull('verification_token')->orWhereNotNull('picking_verified_at')->orWhere('merge_pending_verification', true))->exists()
            || ExportPickingIssue::open()->whereIn('export_planned_pallet_id', $plan->pallets()->select('id'))->exists()) {
            $this->fail('delivery_id', 'Selesaikan picking dan pengembalian yang masih aktif pada RD sebelum memproses Box Not Full.');
        }

        return [$delivery, $plan, $pallet];
    }

    private function supplement(ExportPlannedPallet $pallet, ?ExportDeliveryPlanItem $item, int $pcs, ?int $except = null): ExportPlannedPalletItem
    {
        $target = $item ? $pallet->items()->where('part_setting_id', $item->part_setting_id)
            ->where('pcs_per_box', $pcs)->withCount(['fulfillmentBoxes', 'pendingReplacements'])->first() : null;
        $required = $item ? collect(ExportBoxRequirements::composition($item))->firstWhere('pcs_per_box', $pcs) : null;
        if (! $target || ! $required) {
            $this->fail('pcs_quantity', 'Pelengkap memerlukan alokasi awal part dan PCS Box Not Full yang sama pada pallet tujuan.');
        }
        $pending = ExportNotFullRequest::pending()->where('export_planned_pallet_item_id', $target->id)
            ->when($except, fn ($query) => $query->whereKeyNot($except))->count();
        if ($target->fulfillment_boxes_count + $target->pending_replacements_count + $pending >= $target->box_quantity) {
            $this->fail('pcs_quantity', 'Alokasi ini sudah terisi, direservasi, atau menunggu persetujuan Box Not Full lain.');
        }

        return $target;
    }

    private function addToOrder(ExportNotFullRequest $request, ExportDeliveryPlan $delivery, ExportPalletPlan $plan,
        ExportPlannedPallet $pallet, ?ExportDeliveryPlanItem $item, User $actor): array
    {
        $pcs = $request->pcs_quantity;
        $before = $delivery->only(['revision', 'total_boxes', 'total_pcs']);
        if ($item) {
            $composition = collect(ExportBoxRequirements::composition($item))->keyBy('pcs_per_box');
            $composition->put($pcs, ['pcs_per_box' => $pcs, 'box_quantity' => 1 + ($composition->get($pcs)['box_quantity'] ?? 0)]);
            ExportBoxRequirements::updateComposition($item, $composition->all());
        } else {
            $item = $delivery->items()->create([
                'part_setting_id' => $request->part_setting_id, 'part_number' => $request->part_number,
                'position' => 1 + (int) $delivery->items()->max('position'), 'pcs_per_box' => $request->fixed_qty,
                'pcs_quantity' => $pcs, 'box_quantity' => 1, 'not_full_pcs' => $pcs,
                'box_composition' => [['pcs_per_box' => $pcs, 'box_quantity' => 1]],
            ]);
        }

        $target = $pallet->items()->firstOrNew(['part_setting_id' => $request->part_setting_id, 'pcs_per_box' => $pcs]);
        $target->part_number = $request->part_number;
        $target->box_quantity = 1 + (int) $target->box_quantity;
        $target->save();

        $delivery->update(['revision' => $delivery->revision + 1, 'updated_by' => $actor->id,
            'total_pcs' => $delivery->total_pcs + $pcs, 'total_boxes' => $delivery->total_boxes + 1]);
        $priorRevision = $plan->revision;
        $plan->update(['revision' => $priorRevision + 1, 'delivery_revision' => $delivery->revision, 'updated_by' => $actor->id]);
        $pallet->increment('fulfillment_revision');
        ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)->where('plan_revision', $priorRevision)
            ->whereNull('acknowledged_at')->whereHas('boxes', fn ($boxes) => $boxes->whereNull('placed_at'))
            ->update(['plan_revision' => $plan->revision]);
        AuditService::record('export_delivery_plan', 'updated', 'ExportDeliveryPlan', $delivery->id, $actor->id,
            $before, $delivery->only(['revision', 'total_boxes', 'total_pcs']) + [
                'export_not_full_request_id' => $request->id, 'pallet_id' => $pallet->id,
                'part_number' => $request->part_number, 'added_pcs' => $pcs,
            ], 'Jumlah RD dan pallet ditambah melalui persetujuan Box Not Full Ekspor.');

        return [$item, $target];
    }

    private function assertBoxNumber(string $number, ?int $except = null): void
    {
        if (! preg_match('/^[0-9]{8}$/D', $number)) {
            $this->fail('box_number', 'ID Box wajib tepat 8 angka.');
        }
        BoxIdentity::guardSnapshot($number, BoxIdentity::lastCycle($number));
        if (BoxIdentity::unavailable($number, $except)) {
            $this->fail('box_number', 'ID Box sudah digunakan atau menunggu persetujuan di Lokal atau Ekspor.');
        }
    }

    private function assertPending(ExportNotFullRequest $request, int $revision): void
    {
        if ($request->status !== 'pending' || $request->revision !== $revision) {
            $this->fail('revision', 'Pengajuan berubah atau sudah diproses. Muat ulang halaman.');
        }
    }

    private function audit(ExportNotFullRequest $request, string $action, User $actor, array $before, string $description): void
    {
        AuditService::record('export_not_full', $action, 'ExportNotFullRequest', $request->id, $actor->id,
            $before, $request->fresh()->toArray(), $description);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
