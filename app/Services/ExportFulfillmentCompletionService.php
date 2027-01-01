<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportMasterLocation;
use App\Models\ExportPalletLocationReservation;
use App\Models\ExportPickingIssue;
use App\Models\ExportPlannedPallet;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockMovement;
use App\Models\ExportStockPallet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExportFulfillmentCompletionService
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['fulfillment' => $message]);
    }

    public function assertPalletUnlocked(?ExportStockPallet $pallet): void
    {
        if ($pallet?->export_planned_pallet_id && ExportPlannedPallet::whereKey($pallet->export_planned_pallet_id)->whereNotNull('ready_at')->exists()) {
            $this->fail('Pallet sudah siap dan dikunci. Gunakan Revisi pallet pada pemenuhan permintaan.');
        }
    }

    private function context(int $deliveryId, ?int $palletId, array $data): array
    {
        if ($palletId === null) app(ExportPalletReturnService::class)->assertClear($deliveryId);
        $delivery = ExportDeliveryPlan::with('items')->lockForUpdate()->findOrFail($deliveryId);
        $plan = $delivery->palletPlan()->lockForUpdate()->firstOrFail();
        $pallet = $palletId ? $plan->pallets()->whereKey($palletId)->lockForUpdate()->firstOrFail() : null;
        if (($pallet ? ! $pallet->isConfirmedFor($delivery, $plan) : ! $plan->isFinalFor($delivery)) || $plan->completed_at) {
            $this->fail('Permintaan sudah selesai atau perencanaan belum final.');
        }
        if ($plan->revision !== (int) $data['revision']) {
            $this->fail('Permintaan berubah. Muat ulang sebelum melanjutkan.');
        }
        if ($pallet && $pallet->fulfillment_revision !== (int) $data['fulfillment_revision']) {
            $this->fail('Pallet berubah. Muat ulang rincian pallet.');
        }

        return [$delivery, $plan, $pallet];
    }

    private function run(string $action, int $deliveryId, ?int $palletId, array $data, User $actor, callable $work): void
    {
        app(ExportInventoryService::class)->transaction(function () use ($action, $deliveryId, $palletId, $data, $actor, $work) {
            $hash = hash('sha256', json_encode([$action, $deliveryId, $palletId, $data, $actor->id], JSON_THROW_ON_ERROR));
            $previous = DB::table('export_fulfillment_actions')->where('request_token', $data['request_token'])->first();
            if ($previous) {
                if ($previous->request_hash !== $hash) {
                    $this->fail('Token konfirmasi sudah dipakai untuk data lain.');
                }

                return;
            }
            [$delivery, $plan, $pallet] = $this->context($deliveryId, $palletId, $data);
            if (in_array($action, ['ready', 'completed'], true)) {
                app(ExportNotFullService::class)->assertNoPending($deliveryId);
            }
            if (! $pallet || $action === 'reduced') {
                \App\Models\ExportDeliveryRevision::assertDeliveryAvailable($delivery->id);
            } else {
                \App\Models\ExportDeliveryRevision::assertPalletAvailable($pallet->id);
            }
            $ids = $plan->pallets()->pluck('id');
            if (ExportPickingIssue::open()->where(fn ($q) => $q->whereIn('export_planned_pallet_id', $ids)->orWhere('reported_by', $actor->id))->exists()) {
                $this->fail('Selesaikan issue picking dan konfirmasi pengembalian sebelum melanjutkan.');
            }
            $work($delivery, $plan, $pallet);
            DB::table('export_fulfillment_actions')->insert(['request_token' => $data['request_token'], 'request_hash' => $hash,
                'action' => $action, 'export_delivery_plan_id' => $deliveryId, 'created_by' => $actor->id, 'created_at' => now()]);
        });
    }

    /** Validate both requirement confirmations and all actual contents; surplus stock cannot leave with the pallet. */
    public function contents(ExportPlannedPallet $pallet, bool $allowExpired = false): array
    {
        $items = $pallet->items()->get();
        $query = $pallet->fulfillmentBoxes()->with('stockBox');
        if (app(ExportCustomerStockPolicy::class)->ready()) $query->with('stockBox.customerReservation.customer');
        $commitments = $query->get();
        $physical = ExportStockPallet::where('export_planned_pallet_id', $pallet->id)->whereNull('retired_at')->first();
        if (! $physical || (int) $physical->master_location_id !== $pallet->master_location_id || $items->sum('box_quantity') < 1) {
            $this->fail('Pallet belum memiliki penempatan fisik yang sesuai.');
        }
        $location = ExportMasterLocation::find($pallet->master_location_id);
        if (! $location || ! $location->is_occupied || $location->current_pallet_id || $location->stockLocations()->exists()
            || ! ExportPalletLocationReservation::where('master_location_id', $location->id)->where('export_planned_pallet_id', $pallet->id)->exists()) {
            $this->fail('Lokasi fisik dan reservasi pallet tidak konsisten. Periksa stok ekspor.');
        }
        foreach ($items as $item) {
            $rows = $commitments->where('export_planned_pallet_item_id', $item->id);
            if ($rows->count() !== $item->box_quantity) {
                $this->fail('Seluruh kebutuhan setiap part harus terpenuhi tepat sebelum konfirmasi/revisi.');
            }
            foreach ($rows as $f) {
                if (! $allowExpired) app(ExportCustomerStockPolicy::class)->assertCommitment($f);
                $box = $f->stockBox;
                if (! $allowExpired) {
                    $box?->assertEligible();
                }
                if (! $f->placed_at || ! $f->placed_by || (int) $f->placed_location_id !== $pallet->master_location_id
                    || ! $box || $box->state !== 'stored' || (int) $box->current_pallet_id !== $physical->id
                    || (int) $f->part_setting_id !== $item->part_setting_id || (int) $box->part_setting_id !== $item->part_setting_id
                    || $box->pcs_quantity !== $item->pcs_per_box || $f->pcs_quantity !== $item->pcs_per_box
                    || $box->box_number !== $f->box_number || ! $box->stored_at || ! $box->stored_by) {
                    $this->fail('Identitas, part, PCS, atau posisi box belum sesuai. Periksa penempatan pallet.');
                }
            }
        }
        if ($physical->boxes()->count() !== $commitments->count()) {
            $this->fail('Pallet berisi box di luar permintaan. Pindahkan stok tambahan sebelum konfirmasi.');
        }
        if (ExportPickingIssue::open()->whereIn('export_stock_box_id', $commitments->pluck('export_stock_box_id'))->exists()) {
            $this->fail('Ada box pallet yang masih ditahan issue picking.');
        }

        return [$physical, $items, $commitments];
    }

    public function ready(int $deliveryId, int $palletId, array $data, User $actor): void
    {
        abort_unless($actor->canAccess('export_fulfillment_ready'), 403);
        $this->run('ready', $deliveryId, $palletId, $data, $actor, function ($delivery, $plan, $pallet) use ($data, $actor) {
            if ($pallet->ready_at) {
                $this->fail('Pallet sudah dikonfirmasi siap.');
            }
            [$physical, $items, $commitments] = $this->contents($pallet);
            $sourceId = $pallet->master_location_id;
            $targetId = (int) $data['location_id'];
            $locations = ExportMasterLocation::whereIn('id', [$sourceId, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $locations->get($targetId);
            if (! $target) {
                $this->fail('Pilih lokasi master ekspor.');
            }
            if ($sourceId !== $targetId && ($target->is_occupied || $target->current_pallet_id || $target->stockLocations()->exists()
                || $target->stockPallet()->exists() || $target->reservation()->exists())) {
                $this->fail('Tujuan harus lokasi kosong atau lokasi pallet semula.');
            }
            $claim = ExportPalletLocationReservation::where('export_planned_pallet_id', $pallet->id)->first();
            if (! $claim || (int) $claim->master_location_id !== $sourceId) {
                $this->fail('Reservasi lokasi pallet sudah berubah.');
            }
            $before = ['location' => $pallet->location_code, 'status' => 'terpenuhi'];
            if ($sourceId !== $targetId) {
                app(ExportPalletMoveService::class)->assertPickingIdle($physical);
                foreach ($commitments as $f) {
                    $box = $f->stockBox;
                    ExportStockMovement::create(['export_stock_box_id' => $box->id, 'request_token' => (string) Str::uuid(),
                        'request_hash' => hash('sha256', $data['request_token'].':'.$box->id), 'from_pallet_id' => $physical->id, 'to_pallet_id' => $physical->id,
                        'export_fulfillment_box_id' => $f->id, 'from_location_code' => $pallet->location_code, 'to_location_code' => $target->code,
                        'placed_by' => $actor->id, 'placed_at' => now()]);
                    $box->increment('revision');
                    $f->update(['placed_location_id' => $targetId]);
                }
                $physical->update(['master_location_id' => $targetId, 'location_code' => $target->code]);
                $claim->update(['master_location_id' => $targetId]);
                $locations->get($sourceId)->update(['is_occupied' => false]);
            }
            $target->update(['is_occupied' => true]);
            $pallet->update(['master_location_id' => $targetId, 'location_code' => $target->code, 'ready_at' => now(),
                'ready_by' => $actor->id, 'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
            AuditService::record('export_fulfillment', 'ready', 'ExportPlannedPallet', $pallet->id, $actor->id, $before,
                ['plan_code' => $delivery->plan_code, 'pallet_number' => $pallet->position, 'location' => $target->code,
                    'status' => 'siap', 'total_boxes' => $commitments->count()], 'Pallet ekspor dikonfirmasi siap, lokasi fisik dikonfirmasi dan isi dikunci.');
        });
    }

    public function reopen(int $deliveryId, int $palletId, array $data, User $actor): void
    {
        abort_unless($actor->canAccess('export_fulfillment_reopen'), 403);
        $this->run('reopened', $deliveryId, $palletId, $data, $actor, function ($delivery, $plan, $pallet) use ($actor) {
            if (! $pallet->ready_at) {
                $this->fail('Pallet belum dikonfirmasi siap.');
            }
            $this->contents($pallet, allowExpired: true);
            $pallet->update(['ready_at' => null, 'ready_by' => null, 'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
            AuditService::record('export_fulfillment', 'reopened', 'ExportPlannedPallet', $pallet->id, $actor->id,
                ['status' => 'siap'], ['plan_code' => $delivery->plan_code, 'pallet_number' => $pallet->position,
                    'location' => $pallet->location_code, 'status' => 'menunggu konfirmasi ulang'], 'Kesiapan pallet dibuka ulang untuk koreksi lokasi atau revisi, stok dan jumlah tidak berubah.');
        });
    }

    public function reduction(ExportPlannedPallet $pallet, array $quantities, array $additions = [], bool $planning = false): array
    {
        return app(ExportFulfillmentRevisionService::class)->preview($pallet, $quantities, $additions, $planning);
    }

    public function reduce(int $deliveryId, int $palletId, array $data, User $actor): void
    {
        abort_unless($actor->canAccess('export_fulfillment_revise'), 403);
        $this->run('reduced', $deliveryId, $palletId, $data, $actor, function ($delivery, $plan, $pallet) use ($data, $actor) {
            app(ExportPalletReturnService::class)->assertClear($delivery->id);
            app(ExportPalletPlanningService::class)->assertPalletChangeAllowed($pallet, 'merevisi pallet');
            $preview = $this->reduction($pallet, $data['quantities'], $data['additions'] ?? [], (bool) ($data['planning'] ?? false));
            if (! $preview['planning'] && $preview['total'] === 0 && $plan->pallets()->count() === 1) {
                abort_unless($actor->canDeleteExportDeliveryPlan(), 403, 'Hanya Admin Utama, Admin Warehouse, dan Supervisi yang dapat membatalkan seluruh rencana delivery.');
                abort_unless($actor->canAccess('export_fulfillment_cancel'), 403, 'Menghapus pallet terakhir memerlukan izin Batalkan seluruh permintaan ekspor.');
            }
            if (! hash_equals($preview['fingerprint'], $data['fingerprint'])) {
                $this->fail('Stok atau isi pallet berubah. Tinjau ulang revisi sebelum menyimpan.');
            }
            $pending = ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)
                ->where('plan_revision', $plan->revision)->whereNull('acknowledged_at')->first();
            $before = app(ExportDeliveryPlanService::class)->snapshot($delivery);
            $this->confirmReturns($preview['returns'], $data);
            $reusable = [];
            if ($preview['planning'] && $plan->status === 'final') {
                app(ExportPalletPlanningService::class)->retainFinalConfirmations($plan, $actor);
            }
            $result = app(ExportFulfillmentRevisionService::class)->apply($delivery, $pallet, $preview, $data['destination'] ?? null, $actor, $reusable);
            if ($preview['planning']) {
                app(ExportPalletPlanningService::class)->returnToDraft($plan, $actor);
                if ($preview['canPrepare']) {
                    $notice = app(ExportStockAllocationNoticeService::class)->preparation($plan, $actor);
                    app(ExportStockAllocationService::class)->reserveRevision($delivery, $pallet, $preview['changes'], $actor, $notice);
                    app(ExportPickingService::class)->applyPreparationScanRules($pallet, $notice->id);
                }
            } else {
                $delivery->update(['revision' => $delivery->revision + 1]);
                $plan->update(['revision' => $plan->revision + 1, 'delivery_revision' => $delivery->revision, 'updated_by' => $actor->id]);
                if ($preview['recommended']) {
                    $notices = app(ExportStockAllocationNoticeService::class);
                    $notice = $notices->create($plan, $actor);
                    app(ExportStockAllocationService::class)->reserveRevision($delivery, $pallet, $preview['changes'], $actor, $notice);
                    $notices->acknowledge($delivery->id, $notice->id, $plan->revision, $actor);
                } elseif ($pending?->boxes()->whereNull('placed_at')->exists()) {
                    $pending->update(['plan_revision' => $plan->revision]);
                }
            }
            AuditService::record('export_fulfillment', $preview['difference'] ? 'reduced' : 'revised',
                'ExportPlannedPallet', $pallet->id, $actor->id, $before,
                app(ExportDeliveryPlanService::class)->snapshot($delivery) + ['pallet_number' => $pallet->position,
                    'added_box_quantity' => $preview['added'], 'reduced_box_quantity' => $preview['difference'],
                    'recommended_box_quantity' => $preview['recommended']] + $result,
                $preview['planning'] ? 'Pembagian pallet direvisi dengan acuan jumlah rencana delivery.'
                    : 'Kebutuhan pallet dan rencana delivery diperbarui. Reservasi tambahan mengikuti FIFO dan box terbaru dipilih untuk pengurangan.');
            if (! $preview['planning'] && ! $plan->pallets()->exists()) {
                $this->archiveCancelled($delivery, $plan, $actor, $before, 'Seluruh pallet dihapus melalui revisi.');
            } else {
                app(DeliveryAnnouncementService::class)->sync($delivery);
                if ($preview['planning']) app(ExportStockAllocationService::class)->allocate($actor);
            }
        });
    }

    private function confirmReturns($returns, array $data): void
    {
        if ($returns->isNotEmpty() && ! in_array($data['return_confirmed'] ?? null, [true, 1, '1', 'yes', 'on'], true)) {
            throw ValidationException::withMessages(['return_confirmed' => 'Konfirmasikan penempatan seluruh box yang harus dikembalikan.']);
        }
    }

    public function cancellation(ExportDeliveryPlan $delivery): array
    {
        $previews = $delivery->palletPlan->pallets()->get()->map(function ($pallet) {
            return ['pallet' => $pallet, 'preview' => $this->reduction($pallet, $pallet->items()->pluck('box_quantity', 'id')->map(fn () => 0)->all())];
        });
        if ($previews->isEmpty()) {
            $this->fail('Permintaan tidak memiliki pallet aktif.');
        }
        $returns = $previews->flatMap(fn ($row) => $row['preview']['returns']);
        $released = $previews->flatMap(fn ($row) => $row['preview']['released']);
        $fingerprint = hash('sha256', json_encode($previews->map(fn ($row) => $row['preview']['fingerprint'])->all(), JSON_THROW_ON_ERROR));

        return compact('previews', 'returns', 'released', 'fingerprint');
    }

    public function cancel(int $deliveryId, array $data, User $actor): void
    {
        abort_unless($actor->canAccess('export_fulfillment_cancel'), 403);
        abort_unless($actor->canDeleteExportDeliveryPlan(), 403, 'Hanya Admin Utama, Admin Warehouse, dan Supervisi yang dapat membatalkan seluruh rencana delivery.');
        $this->run('cancelled', $deliveryId, null, $data, $actor, function ($delivery, $plan) use ($data, $actor) {
            $preview = $this->cancellation($delivery);
            if (! hash_equals($preview['fingerprint'], $data['fingerprint'])) {
                $this->fail('Isi permintaan berubah. Tinjau ulang pembatalan.');
            }
            $this->confirmReturns($preview['returns'], $data);
            $destination = $data['destination'] ?? null;
            if ($destination && str_starts_with($destination, 'pallet:')) {
                $targetId = (int) substr($destination, 7);
                if ($preview['previews']->contains(fn ($row) => (int) $row['preview']['physical']?->id === $targetId)) {
                    $this->fail('Tujuan pengembalian tidak boleh pallet dalam permintaan yang dibatalkan.');
                }
            }
            $original = app(ExportDeliveryPlanService::class)->snapshot($delivery);
            $reusable = [];
            foreach ($preview['previews'] as $row) {
                $before = app(ExportDeliveryPlanService::class)->snapshot($delivery);
                $result = app(ExportFulfillmentRevisionService::class)->apply($delivery, $row['pallet'], $row['preview'], $destination, $actor, $reusable);
                AuditService::record('export_fulfillment', 'reduced', 'ExportPlannedPallet', $row['pallet']->id, $actor->id,
                    $before, app(ExportDeliveryPlanService::class)->snapshot($delivery) + ['pallet_number' => $row['pallet']->position] + $result,
                    'Pembatalan permintaan: pengembalian box dan pelepasan reservasi pallet.');
            }
            $delivery->update(['revision' => $delivery->revision + 1]);
            $plan->update(['revision' => $plan->revision + 1, 'delivery_revision' => $delivery->revision, 'updated_by' => $actor->id]);
            $this->archiveCancelled($delivery, $plan, $actor, $original, $data['reason']);
        });
    }

    private function archiveCancelled($delivery, $plan, User $actor, array $before, string $reason): void
    {
        abort_unless($actor->canDeleteExportDeliveryPlan(), 403);
        $plan->reservations()->delete();
        $plan->update(['status' => 'cancelled']);
        $delivery->update(['status' => 'cancelled', 'updated_by' => $actor->id]);
        $delivery->delete();
        app(DeliveryAnnouncementService::class)->sync($delivery);
        app(ExportNotFullService::class)->cancelPending($delivery->id, $actor);
        AuditService::record('export_fulfillment', 'cancelled', 'ExportDeliveryPlan', $delivery->id, $actor->id, $before,
            ['plan_code' => $delivery->plan_code, 'customer_name' => $delivery->customer_name, 'status' => 'cancelled', 'reason' => $reason],
            'Permintaan ekspor dibatalkan setelah pengembalian fisik dan pelepasan reservasi, tidak dicatat sebagai pengiriman.');
    }

    public function complete(int $deliveryId, array $data, User $actor): void
    {
        abort_unless($actor->canAccess('export_fulfillment_complete'), 403);
        $this->run('completed', $deliveryId, null, $data, $actor, function ($delivery, $plan) use ($actor) {
            $pallets = $plan->pallets()->get();
            if ($pallets->isEmpty() || $pallets->contains(fn ($p) => ! $p->ready_at)) {
                $this->fail('Konfirmasikan semua pallet siap sebelum menyelesaikan permintaan.');
            }
            $snapshot = app(ExportDeliveryPlanService::class)->snapshot($delivery);
            $snapshot['pallets'] = [];
            $snapshot['boxes'] = [];
            $policy = app(ExportCustomerStockPolicy::class);
            $customers = $policy->ready();
            $recipient = $customers ? $policy->customerId($delivery) : null;
            foreach ($pallets as $pallet) {
                [$physical, , $rows] = $this->contents($pallet);
                $snapshot['pallets'][] = ['pallet_number' => $pallet->position, 'location' => $pallet->location_code,
                    'total_boxes' => $rows->count(), 'ready_at' => $pallet->ready_at->toDateTimeString(), 'ready_by' => $pallet->ready_by];
                foreach ($rows as $f) {
                    $box = $f->stockBox;
                    // contents() loaded these relationships inside the inventory lock.
                    $customerSnapshot = $customers ? ['owner_customer' => $box->customer_owner_label,
                        'owner_customer_id' => $box->customerReservation?->export_customer_id,
                        'recipient_customer_id' => $recipient] : [];
                    $snapshot['boxes'][] = ['box_number' => $box->box_number, 'box_id' => $box->id, 'identity_cycle' => (int) $box->identity_cycle, 'part_number' => $box->part_number,
                        'pcs_quantity' => $box->pcs_quantity, 'warehouse_location' => $pallet->location_code,
                        'pallet_number' => $pallet->position, 'first_received_at' => $box->first_received_at->toDateTimeString(),
                        'commitment_id' => $f->id, 'reserved_at' => $f->reserved_at?->toDateTimeString(), 'placed_at' => $f->placed_at?->toDateTimeString(),
                        'picking_required' => $f->picking_required, 'picking_verified_at' => $f->picking_verified_at?->toDateTimeString(),
                        'automatic_general_stock' => $f->automatic_general_stock] + $customerSnapshot;
                    $policy->closeException($f, 'consumed');
                    $box->update(['state' => 'shipped', 'current_pallet_id' => null, 'revision' => $box->revision + 1]);
                    $box->delete();
                }
                ExportMasterLocation::whereKey($pallet->master_location_id)->update(['is_occupied' => false]);
                $physical->update(['master_location_id' => null, 'export_planned_pallet_id' => null, 'retired_at' => now()]);
            }
            $plan->reservations()->delete();
            $plan->update(['completed_at' => now(), 'completed_by' => $actor->id]);
            $delivery->update(['status' => 'completed', 'updated_by' => $actor->id]);
            $delivery->delete();
            app(DeliveryAnnouncementService::class)->sync($delivery, $snapshot['boxes']);
            AuditService::record('export_fulfillment', 'completed', 'ExportDeliveryPlan', $delivery->id, $actor->id, $snapshot,
                ['plan_code' => $delivery->plan_code, 'customer_name' => $delivery->customer_name, 'status' => 'completed',
                    'total_boxes' => count($snapshot['boxes']), 'total_pcs_quantity' => array_sum(array_column($snapshot['boxes'], 'pcs_quantity')),
                    'deleted' => true, 'completed_at' => now()->toDateTimeString()],
                'Seluruh box permintaan ekspor dikonfirmasi sudah keluar gudang. Stok/pallet dikeluarkan dari daftar aktif dan lokasi dibebaskan.');
        });
    }
}
