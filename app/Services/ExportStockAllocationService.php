<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportDeliveryRevision;
use App\Models\ExportFulfillmentBox;
use App\Models\ExportPalletPlan;
use App\Models\ExportPickingIssue;
use App\Models\ExportPlannedPallet;
use App\Models\ExportPlannedPalletItem;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\ExportStockPallet;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ExportStockAllocationService
{
    /** Caller holds ExportInventoryService's lock. Existing commitments are retained. */
    public function allocate(User $actor, ?array $partIds = null, ?ExportStockAllocationNotice $notice = null): int
    {
        if ($notice === null) {
            return $this->allocateCompletePallets($actor, $partIds);
        }

        $deliveries = ExportDeliveryPlan::whereHas('palletPlan', fn ($q) => $q->whereKey($notice->export_pallet_plan_id)->where('status', 'final'))
            ->orderBy('id')->lockForUpdate()->get();
        $plans = ExportPalletPlan::whereIn('export_delivery_plan_id', $deliveries->modelKeys())
            ->where('status', 'final')->with(['reservations', 'pallets.location',
                'pallets.items' => fn ($q) => $q->withCount(['fulfillmentBoxes', 'pendingReplacements'])])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('export_delivery_plan_id');
        $allocated = 0;
        $changed = [];
        $held = ExportDeliveryRevision::heldPalletIds()->pluck('h.pallet_id')->flip();
        foreach ($deliveries->sortBy(fn ($d) => [$d->delivery_deadline->format('Y-m-d'), $d->id]) as $delivery) {
            $plan = $plans->get($delivery->id);
            if (! $plan || $plan->delivery_revision !== $delivery->revision) {
                continue;
            }
            foreach ($plan->pallets as $pallet) {
                foreach ($pallet->items as $item) {
                    if ($pallet->ready_at || $held->has($pallet->id)) {
                        continue;
                    }
                    if ($partIds !== null && ! in_array($item->part_setting_id, $partIds, true)) {
                        continue;
                    }
                    $remaining = $item->box_quantity - $item->fulfillment_boxes_count - $item->pending_replacements_count;
                    if ($remaining <= 0) {
                        continue;
                    }
                    $boxes = $this->availableBoxes($item->part_setting_id, $item->pcs_per_box, $delivery)
                        ->limit($remaining)->lockForUpdate()->get();
                    if ($boxes->isEmpty()) {
                        continue;
                    }
                    $claim = $plan->reservations->firstWhere('export_planned_pallet_id', $pallet->id);
                    if (! $pallet->location || ! $claim || $claim->master_location_id !== $pallet->master_location_id) {
                        throw ValidationException::withMessages(['allocation' => 'Reservasi lokasi pallet tidak sesuai. Periksa perencanaan sebelum menerima box.']);
                    }
                    foreach ($boxes as $box) {
                        $this->reserve($delivery, $pallet, $item, $box, $actor, $notice, automatic: true);
                        $allocated++;
                        $changed[$delivery->id] = $delivery;
                    }
                }
            }
        }

        $this->persistPickingRequirements($notice);

        if ($changed) {
            app(DeliveryAnnouncementService::class)->syncOrders($changed);
        }

        return $allocated;
    }

    private function allocateCompletePallets(User $actor, ?array $partIds): int
    {
        $plans = ExportPalletPlan::where('status', 'final')->whereNull('completed_at')
            ->whereHas('deliveryPlan', fn ($query) => $query->whereColumn('export_delivery_plans.revision', 'export_pallet_plans.delivery_revision'))
            ->when($partIds !== null, fn ($query) => $query->whereHas('pallets.items', fn ($items) => $items->whereIn('part_setting_id', $partIds)))
            ->with(['deliveryPlan', 'reservations', 'pallets.location',
                'pallets.items' => fn ($query) => $query->withCount(['fulfillmentBoxes', 'pendingReplacements'])])
            ->orderBy('id')->lockForUpdate()->get()
            ->sortBy(fn ($plan) => [$plan->deliveryPlan->delivery_deadline->format('Y-m-d'), $plan->export_delivery_plan_id]);
        $held = \App\Models\ExportDeliveryRevision::heldPalletIds()->pluck('h.pallet_id')->flip();
        $allocated = 0;
        $changed = [];

        foreach ($plans as $plan) {
            $delivery = $plan->deliveryPlan;
            foreach ($plan->pallets as $pallet) {
                $claim = $plan->reservations->firstWhere('export_planned_pallet_id', $pallet->id);
                if ($pallet->ready_at || $held->has($pallet->id) || ! $pallet->location
                    || ! $claim || (int) $claim->master_location_id !== (int) $pallet->master_location_id) {
                    continue;
                }
                $items = $pallet->items->filter(fn ($item) => $item->fulfillment_boxes_count < $item->box_quantity);
                if ($items->isEmpty() || $items->contains(fn ($item) => $item->pending_replacements_count > 0)
                    || ($partIds !== null && ! $items->contains(fn ($item) => in_array((int) $item->part_setting_id, $partIds, true)))) {
                    continue;
                }
                $selections = [];
                foreach ($items as $item) {
                    $needed = $item->box_quantity - $item->fulfillment_boxes_count;
                    $boxes = $this->placementCandidates($item, $delivery)->limit($needed)->lockForUpdate()->get();
                    if ($boxes->count() !== $needed) {
                        continue 2;
                    }
                    $selections[$item->id] = $boxes;
                }

                $notice = app(ExportStockAllocationNoticeService::class)->preparation($plan, $actor);
                foreach ($items as $item) {
                    foreach ($selections[$item->id] as $box) {
                        $this->reserve($delivery, $pallet, $item, $box, $actor, $notice, automatic: true);
                        $allocated++;
                    }
                }
                app(ExportPickingService::class)->applyPreparationScanRules($pallet, $notice->id);
                $changed[$delivery->id] = $delivery;
            }
        }
        if ($changed) {
            app(DeliveryAnnouncementService::class)->syncOrders($changed);
        }

        return $allocated;
    }

    public function placementCandidates(ExportPlannedPalletItem $item, ExportDeliveryPlan $delivery): Builder
    {
        return $this->storedFreeBoxes($this->availableBoxes($item->part_setting_id, $item->pcs_per_box, $delivery))
            ->whereHas('currentPallet', fn ($pallet) => $pallet->whereNull('export_planned_pallet_id')
                ->orWhere('export_planned_pallet_id', $item->export_planned_pallet_id));
    }

    private function storedFreeBoxes(Builder $query): Builder
    {
        return $query->where('export_stock_boxes.state', 'stored')->whereNotNull('export_stock_boxes.stored_at')->whereNotNull('export_stock_boxes.stored_by')
            ->whereHas('currentPallet', fn ($pallet) => $pallet->whereNull('retired_at')->whereNotNull('master_location_id'))
            ->whereHas('currentPallet.location', fn ($location) => $location->where('is_occupied', true)
                ->whereNull('current_pallet_id')->whereDoesntHave('stockLocations'));
    }

    public function placementStockCounts(array $partIds): Collection
    {
        $query = $this->storedFreeBoxes($this->freeBoxes())->whereIn('export_stock_boxes.part_setting_id', $partIds)
            ->join('export_stock_pallets as source', 'source.id', '=', 'export_stock_boxes.current_pallet_id')
            ->select(['export_stock_boxes.part_setting_id', 'export_stock_boxes.pcs_quantity', 'source.export_planned_pallet_id'])
            ->selectRaw('COUNT(*) as box_count')->groupBy('export_stock_boxes.part_setting_id', 'export_stock_boxes.pcs_quantity', 'source.export_planned_pallet_id');
        if (app(ExportCustomerStockPolicy::class)->ready()) {
            $query->leftJoin('export_box_customer_reservations as owner', 'owner.export_stock_box_id', '=', 'export_stock_boxes.id')
                ->addSelect('owner.export_customer_id')->groupBy('owner.export_customer_id');
        }

        return $query->toBase()->get()->groupBy(fn ($row) => ExportBoxRequirements::key($row->part_setting_id, $row->pcs_quantity));
    }

    /** Not Full splitting must leave suitable boxes for outstanding full-box demand. */
    public function stockNeededForFullBoxes(int $partId, int $pcs): array
    {
        $held = \App\Models\ExportDeliveryRevision::heldPalletIds();
        $items = ExportPlannedPalletItem::where('part_setting_id', $partId)->where('pcs_per_box', $pcs)
            ->whereNotIn('export_planned_pallet_id', $held)
            ->whereHas('pallet', fn ($pallet) => $pallet->whereNull('ready_at'))
            ->whereHas('pallet.palletPlan', fn ($plan) => $plan->where('status', 'final')->whereNull('completed_at')
                ->whereHas('deliveryPlan', fn ($delivery) => $delivery->whereColumn('export_delivery_plans.revision', 'export_pallet_plans.delivery_revision')))
            ->with('pallet.palletPlan.deliveryPlan')->withCount(['fulfillmentBoxes', 'pendingReplacements'])->get()
            ->sortBy(fn ($item) => [$item->pallet->palletPlan->deliveryPlan->delivery_deadline->toDateString(),
                $item->pallet->palletPlan->export_delivery_plan_id, $item->pallet->position]);
        $ids = [];
        foreach ($items as $item) {
            $need = $item->box_quantity - $item->fulfillment_boxes_count - $item->pending_replacements_count;
            if ($need > 0) {
                $ids = array_merge($ids, $this->placementCandidates($item, $item->pallet->palletPlan->deliveryPlan)
                    ->whereNotIn('export_stock_boxes.id', $ids)->limit($need)->pluck('export_stock_boxes.id')->all());
            }
        }

        return $ids;
    }

    public function availableBoxes(int $partId, int $pcs, ?ExportDeliveryPlan $delivery = null): Builder
    {
        return app(ExportCustomerStockPolicy::class)->automaticCandidates($this->unassignedBoxes($partId, $pcs), $delivery);
    }

    public function unassignedBoxes(int $partId, int $pcs): Builder
    {
        return $this->freeBoxes()->where('part_setting_id', $partId)->where('pcs_quantity', $pcs)
            ->with('currentPallet')->orderBy('first_received_at')->orderBy('id');
    }

    private function freeBoxes(): Builder
    {
        return ExportStockBox::eligible()
            ->whereDoesntHave('fulfillment')->whereNotIn('export_stock_boxes.box_number', ExportPickingIssue::open()->select('box_number'));
    }

    /** Preview only the added need. Leave FIFO stock for earlier unmet demand. */
    public function revisionCandidates(ExportPlannedPallet $pallet, int $partId, int $pcs, int $count, ?Builder $available = null): Collection
    {
        $plan = $pallet->palletPlan;
        $delivery = $plan->deliveryPlan;
        $deadline = $delivery->delivery_deadline->format('Y-m-d');
        $prior = ExportPlannedPalletItem::where('part_setting_id', $partId)->where('pcs_per_box', $pcs)
            ->whereHas('pallet', function ($row) use ($pallet, $plan, $delivery, $deadline) {
                $row->whereNull('ready_at')->whereNotIn('id', ExportDeliveryRevision::heldPalletIds())->where(function ($priority) use ($pallet, $plan, $delivery, $deadline) {
                    $priority->where(fn ($same) => $same->where('export_pallet_plan_id', $plan->id)->where('position', '<', $pallet->position))
                        ->orWhereHas('palletPlan', fn ($other) => $other->where('status', 'final')->whereHas('deliveryPlan',
                            fn ($d) => $d->whereColumn('export_delivery_plans.revision', 'export_pallet_plans.delivery_revision')
                                ->where(fn ($order) => $order->where('delivery_deadline', '<', $deadline)
                                    ->orWhere(fn ($tie) => $tie->where('delivery_deadline', $deadline)->where('id', '<', $delivery->id)))));
                });
            })
            ->with('pallet.palletPlan.deliveryPlan')->withCount(['fulfillmentBoxes', 'pendingReplacements'])->get()
            ->sortBy(fn ($row) => [$row->pallet->palletPlan->deliveryPlan->delivery_deadline->format('Y-m-d'),
                $row->pallet->palletPlan->deliveryPlan->id, $row->pallet->position, $row->id]);
        // Eligibility differs per customer. Consume earlier demands in one shared simulation.
        $used = [];
        foreach ($prior as $row) {
            $need = max(0, $row->box_quantity - $row->fulfillment_boxes_count - $row->pending_replacements_count);
            if (! $need) continue;
            $taken = $this->availableBoxes($partId, $pcs, $row->pallet->palletPlan->deliveryPlan)
                ->whereNotIn('export_stock_boxes.id', $used)->limit($need)->pluck('export_stock_boxes.id')->all();
            $used = array_merge($used, $taken);
        }
        return ($available ?? $this->availableBoxes($partId, $pcs, $delivery))->whereNotIn('export_stock_boxes.id', $used)
            ->whereDoesntHave('currentPallet', fn ($source) => $source->whereNotNull('export_planned_pallet_id'))->limit($count)->get();
    }

    /** Commit the already validated preview while holding the inventory mutex. */
    public function reserveRevision(ExportDeliveryPlan $delivery, ExportPlannedPallet $pallet, array $changes, User $actor, ExportStockAllocationNotice $notice): void
    {
        $items = $pallet->items()->get()->keyBy(fn ($item) => ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box));
        foreach ($changes as $key => $change) {
            foreach ($change['candidates'] as $box) {
                $this->reserve($delivery, $pallet, $items->get($key), $box, $actor, $notice, automatic: true);
            }
        }
        $this->persistPickingRequirements($notice);
    }

    private function persistPickingRequirements(ExportStockAllocationNotice $notice): void
    {
        // Keep the requirement even if another destination is revised after allocation.
        $requiredIds = $notice->boxes()->whereNull('placed_at')->requiresPickingScan()->pluck('id');
        ExportFulfillmentBox::whereKey($requiredIds->all())->update(['picking_required' => true]);
    }

    public function reserve(ExportDeliveryPlan $delivery, ExportPlannedPallet $pallet, ExportPlannedPalletItem $item, ExportStockBox $box, User $actor, ?ExportStockAllocationNotice $notice, bool $automatic = false, bool $manualReplacement = false): void
    {
        if (($box->state === 'stored' && (! $box->currentPallet || $box->currentPallet->retired_at || ! $box->stored_at || ! $box->stored_by))
            || ($box->state === 'received' && $box->current_pallet_id !== null)) {
            throw ValidationException::withMessages(['allocation' => 'Penempatan stok ekspor tidak konsisten. Periksa box '.$box->box_number.'.']);
        }
        $alreadyThere = $box->state === 'stored'
            && (int) $box->currentPallet->export_planned_pallet_id === $pallet->id
            && (int) $box->currentPallet->master_location_id === $pallet->master_location_id;
        $noticeId = ! $alreadyThere && (int) $notice?->export_pallet_plan_id === (int) $pallet->export_pallet_plan_id
            ? $notice?->id : null;
        $policy = app(ExportCustomerStockPolicy::class);
        $automaticGeneralStock = $automatic && $delivery->allowsAutomaticGeneralStock()
            && $policy->customerId($delivery) !== null && $policy->ownerId($box) === null;
        $commitment = ExportFulfillmentBox::create([
            'allocation_notice_id' => $noticeId,
            'automatic_general_stock' => $automaticGeneralStock,
            'export_stock_box_id' => $box->id, 'box_number' => $box->box_number,
            'export_planned_pallet_item_id' => $item->id, 'part_setting_id' => $box->part_setting_id,
            'pcs_quantity' => $box->pcs_quantity, 'first_received_at' => $box->first_received_at,
            'reserved_at' => now(), 'reserved_by' => $actor->id,
            'placed_at' => $alreadyThere ? $box->stored_at : null,
            'placed_by' => $alreadyThere ? $box->stored_by : null,
            'placed_location_id' => $alreadyThere ? $pallet->master_location_id : null,
            'picking_required' => $noticeId && $box->current_pallet_id && ExportStockPallet::whereKey($box->current_pallet_id)->mixed()->exists(),
        ]);
        $box->increment('revision');
        AuditService::record('export_stock_reservation', 'reserved', 'ExportStockBox', $box->id, $actor->id,
            [], ['box_number' => $box->box_number, 'commitment_id' => $commitment->id,
                'delivery_id' => $delivery->id, 'planned_pallet_id' => $pallet->id,
                'automatic_general_stock' => $automaticGeneralStock,
                'allocation_notice_id' => $commitment->allocation_notice_id,
                'recommendation_transaction' => $commitment->allocation_notice_id ? ExportReceivingTransactionService::code('recommendation', $commitment->allocation_notice_id, $pallet->id) : null,
                'first_received_at' => $box->first_received_at->toDateTimeString(), 'already_at_target' => $alreadyThere],
            $manualReplacement ? 'Box pengganti dipilih manual dan direservasi untuk pallet delivery.'
                : 'Box ekspor direservasi sesuai tenggat, nomor pallet, dan FIFO.');
    }
}
