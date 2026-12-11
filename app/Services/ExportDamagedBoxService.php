<?php

namespace App\Services;

use App\Models\ExportDamagedBoxReplacement;
use App\Models\ExportDeliveryPlan;
use App\Models\ExportNotFullRequest;
use App\Models\ExportPickingIssue;
use App\Models\ExportPlannedPalletItem;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ExportDamagedBoxService
{
    public function __construct(private readonly ExportStockAllocationService $allocation)
    {
    }

    /** Called after confirmation, while the box row and inventory mutex are locked. */
    public function removeCommittedBox(ExportStockBox $box, array $data, User $actor): ExportDamagedBoxReplacement
    {
        abort_unless($actor->canAccess('export_stock_delete_box'), 403);
        if (! in_array($data['physically_removed'] ?? null, [true, 1, '1', 'yes', 'on', 'true'], true)) {
            throw ValidationException::withMessages(['physically_removed' => 'Konfirmasikan box sudah dipisahkan dari stok fisik.']);
        }
        $box->loadMissing(['currentPallet.location', 'fulfillment.plannedItem.pallet.palletPlan.deliveryPlan']);
        $commitment = $box->fulfillment;
        $item = $commitment->plannedItem;
        $pallet = $item->pallet;
        \App\Models\ExportDeliveryRevision::assertPalletAvailable($pallet->id);
        $plan = $pallet->palletPlan;
        $delivery = $plan->deliveryPlan;
        $physical = $box->currentPallet;
        $location = $physical?->location;
        $blocked = match (true) {
            ! $delivery || ! $plan->isFinalFor($delivery) || $plan->completed_at || $delivery->status !== 'draft' =>
                'Penghapusan box teralokasi tersedia untuk delivery final yang masih berjalan.',
            ! in_array($box->state, ['received', 'stored'], true) || $box->expired_status === 'handled' =>
                'Box sedang dalam penanganan stok lain atau sudah keluar.',
            $box->state === 'stored' && (! $physical || $physical->retired_at || ! $location?->is_occupied
                || $location->current_pallet_id || $location->stockLocations()->exists()) =>
                'Lokasi stok fisik tidak konsisten. Periksa posisi box terlebih dahulu.',
            $box->state === 'received' && $box->current_pallet_id !== null,
            $physical?->export_planned_pallet_id && (int) $physical->export_planned_pallet_id !== $pallet->id =>
                'Pallet fisik berbeda dari pencatatan delivery. Periksa posisi box terlebih dahulu.',
            ExportPickingIssue::open()->where('box_number', $box->box_number)->exists(),
            ExportNotFullRequest::where('status', 'prepared')->where('preparation->source_box_id', $box->id)->exists() =>
                'Selesaikan issue picking atau penyiapan Box Not Full yang menahan box ini.',
            default => null,
        };
        if ($blocked) {
            $this->fail($blocked);
        }
        $pending = ExportDamagedBoxReplacement::create(['damaged_box_id' => $box->id, 'item_id' => $item->id]);
        $audit = [
            'damage_replacement_id' => $pending->id, 'delivery_id' => $delivery->id, 'plan_code' => $delivery->plan_code,
            'planned_pallet_id' => $pallet->id, 'pallet_number' => $pallet->position, 'commitment_id' => $commitment->id,
            'was_ready' => $pallet->ready_at !== null, 'was_placed' => $commitment->placed_at !== null,
            'picking_started' => $commitment->picking_started_at !== null, 'picking_verified' => $commitment->picking_verified_at !== null,
        ];
        $commitment->delete();
        $pallet->update(['ready_at' => null, 'ready_by' => null, 'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
        app(ExportStockAdminService::class)->archiveBox($box, $data['reason'], $actor, $audit);
        app(ExportNotFullService::class)->sync($delivery, $actor);
        app(DeliveryAnnouncementService::class)->sync($delivery);

        return $pending;
    }

    public function needsReplacement(ExportDamagedBoxReplacement $replacement): bool
    {
        $replacement->loadMissing('item.pallet.palletPlan.deliveryPlan');
        $item = $replacement->item;
        $plan = $item?->pallet->palletPlan;
        $delivery = $plan?->deliveryPlan;

        return $replacement->replacement_box_id === null && $replacement->cancelled_at === null && $delivery?->status === 'draft'
            && $plan->isFinalFor($delivery) && ! $plan->completed_at && ! $item->pallet->ready_at
            && $item->fulfillmentBoxes()->count() < $item->box_quantity;
    }

    public function candidates(ExportPlannedPalletItem $item): Builder
    {
        return $this->allocation->unassignedBoxes($item->part_setting_id, $item->pcs_per_box)
            ->with('customerReservation.customer')
            ->where(fn ($box) => $box->whereNull('expired_status')->orWhere('expired_status', '<>', 'handled'))
            ->whereNotIn('export_stock_boxes.id', ExportNotFullRequest::where('status', 'prepared')
                ->whereNotNull('preparation->source_box_id')->select('preparation->source_box_id'))
            ->where(function ($stock) {
                $stock->where(fn ($received) => $received->where('state', 'received')->whereNull('current_pallet_id'))
                    ->orWhere(fn ($stored) => $stored->where('state', 'stored')->whereNotNull('stored_at')->whereNotNull('stored_by')
                        ->whereHas('currentPallet', fn ($pallet) => $pallet->whereNull('retired_at')->whereNull('export_planned_pallet_id')
                            ->whereHas('location', fn ($location) => $location->where('is_occupied', true)
                                ->whereNull('current_pallet_id')->whereDoesntHave('stockLocations')->whereDoesntHave('reservation'))
                            ->whereDoesntHave('boxes.fulfillment', fn ($pick) => $pick->whereNotNull('picking_started_at')->whereNull('placed_at'))));
            });
    }

    public function fifo(ExportPlannedPalletItem $item, ExportDeliveryPlan $delivery): ?ExportStockBox
    {
        $query = app(ExportCustomerStockPolicy::class)->automaticCandidates($this->candidates($item), $delivery);

        return $this->allocation->revisionCandidates($item->pallet, $item->part_setting_id, $item->pcs_per_box, 1, $query)->first();
    }

    public function assign(int $id, array $data, User $actor): ExportDamagedBoxReplacement
    {
        abort_unless($actor->canAccess('export_stock_delete_box'), 403);

        return app(ExportInventoryService::class)->transaction(function () use ($id, $data, $actor) {
            $replacement = ExportDamagedBoxReplacement::lockForUpdate()->findOrFail($id);
            if (! $this->needsReplacement($replacement)) {
                $this->fail('Kebutuhan box pengganti ini sudah berubah. Muat ulang detail delivery.');
            }
            $item = $replacement->item;
            $pallet = $item->pallet;
            \App\Models\ExportDeliveryRevision::assertPalletAvailable($pallet->id);
            $plan = $pallet->palletPlan;
            $delivery = $plan->deliveryPlan;
            if ($pallet->fulfillment_revision !== (int) $data['pallet_revision'] || $plan->revision !== (int) $data['plan_revision']) {
                $this->fail('Isi pallet atau aturan delivery berubah. Pilih ulang box pengganti.');
            }
            [$boxId, $revision] = explode(':', $data['candidate'], 2);
            $automatic = $data['mode'] === 'fifo';
            $box = $automatic ? $this->fifo($item, $delivery)
                : $this->candidates($item)->whereKey((int) $boxId)->lockForUpdate()->first();
            if (! $box || $box->id !== (int) $boxId || $box->revision !== (int) $revision) {
                $this->fail('Pilihan box pengganti berubah. Muat ulang pilihan yang tersedia.');
            }

            $policy = app(ExportCustomerStockPolicy::class);
            $owner = $policy->ownerId($box);
            $reason = trim($data['reason'] ?? '');
            $exception = null;
            if (! $automatic && $owner !== $policy->customerId($delivery)) {
                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => 'Isi alasan penggunaan stok Umum atau milik customer lain.']);
                }
                $exception = app(ExportCustomerStockExceptionService::class)->authorizeBox($delivery, $item, $box, $owner, $actor, $reason);
            }

            $claim = $plan->reservations()->where('export_planned_pallet_id', $pallet->id)->first();
            if (! $pallet->location || $claim?->master_location_id != $pallet->master_location_id) {
                $this->fail('Reservasi lokasi pallet tujuan sudah berubah. Periksa perencanaan.');
            }
            $notice = ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)
                ->where('plan_revision', $plan->revision)->whereNull('acknowledged_at')->first();
            $hasPendingReview = $notice?->boxes()->exists() ?? false;
            $notices = app(ExportStockAllocationNoticeService::class);
            if (! $notice) {
                $plan->increment('revision');
                $notice = $notices->create($plan, $actor);
            }
            $this->allocation->reserve($delivery, $pallet, $item, $box, $actor, $notice,
                automatic: $automatic, manualReplacement: ! $automatic);
            if (! $hasPendingReview) {
                $notices->acknowledge($delivery->id, $notice->id, $plan->revision, $actor);
            }
            if ($exception) {
                app(ExportCustomerReservationService::class)->event($box, 'exception_created', $actor->id, [], $exception->fresh()->toArray(), $reason);
            }
            $replacement->update(['replacement_box_id' => $box->id]);
            $pallet->increment('fulfillment_revision');
            app(ExportNotFullService::class)->sync($delivery, $actor);
            app(DeliveryAnnouncementService::class)->sync($delivery);
            AuditService::record('export_stock_admin', 'damage_replaced', 'ExportStockBox', $box->id, $actor->id,
                ['damaged_box_id' => $replacement->damaged_box_id, 'box_number' => $replacement->damagedBox->box_number],
                ['box_number' => $box->box_number, 'damage_replacement_id' => $replacement->id, 'delivery_id' => $delivery->id,
                    'pallet_number' => $pallet->position, 'selection_mode' => $data['mode'],
                    'owner_customer_name' => $box->customer_owner_label, 'recipient_customer_name' => $delivery->customer_name,
                    'reason' => $reason],
                'Box pengganti untuk kerusakan direservasi ke pallet delivery.');

            return $replacement;
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['stock' => $message]);
    }
}
