<?php

namespace App\Services;

use App\Models\ExportCustomerStockException;
use App\Models\ExportDeliveryPlan;
use App\Models\ExportDeliveryRevision;
use App\Models\ExportPalletPlan;
use App\Models\ExportPickingIssue;
use App\Models\ExportStockAllocationNotice;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ExportDeliveryAdjustmentService
{
    public function __construct(private readonly ExportFulfillmentRevisionService $fulfillment)
    {
    }

    public function preview(ExportDeliveryPlan $delivery, ExportPalletPlan $plan, array $proposal): array
    {
        $pallets = $plan->pallets()->with('items.fulfillmentBoxes.stockBox.currentPallet', 'items.fulfillmentBoxes.stockBox.customerReservation')->get()->keyBy('id');
        foreach ($pallets as $pallet) {
            foreach ($pallet->items as $item) {
                $item->setRelation('pallet', $pallet);
                foreach ($item->fulfillmentBoxes as $commitment) {
                    $commitment->setRelation('plannedItem', $item);
                }
            }
        }
        $items = $pallets->flatMap->items->keyBy('id');
        $commitments = $items->flatMap->fulfillmentBoxes->keyBy('id');
        $recipientChanged = app(ExportCustomerStockPolicy::class)->customerId($delivery) !== $proposal['customer_id']
            || $delivery->customer_name !== $proposal['customer_name'];
        $desired = ExportBoxRequirements::catalogForItems(collect($proposal['items'])->map(fn ($row) => (object) $row));
        $groups = $items->groupBy(fn ($item) => ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box));
        $targets = [];
        $selected = collect();
        $changes = [];
        $affected = [];
        $preferred = (int) ($proposal['additional_pallet_id'] ?? 0);
        if ($preferred && ! $pallets->has($preferred)) {
            throw ValidationException::withMessages(['additional_pallet_id' => 'Pallet untuk kebutuhan tambahan sudah berubah.']);
        }

        $exceptions = ExportCustomerStockException::whereIn('fulfillment_id', $commitments->keys())
            ->where('status', 'active')->get()->keyBy('fulfillment_id');
        $sourceChanged = $delivery->automaticStockSource() !== $proposal['automatic_stock_source'];
        foreach ($groups->keys()->merge($desired->keys())->unique() as $key) {
            $rows = $groups->get($key, collect());
            $new = $desired->get($key);
            $quantity = $new['required'] ?? 0;
            $existing = $rows->flatMap->fulfillmentBoxes->values();
            $keep = $existing;
            if ($recipientChanged || $sourceChanged || $quantity !== $rows->sum('box_quantity')) {
                $keep = $existing->filter(function ($commitment) use ($items, $proposal, $recipientChanged, $exceptions) {
                    $item = $items->get($commitment->export_planned_pallet_item_id);
                    $box = $commitment->stockBox;
                    if (! $box || $box->part_setting_id != $item->part_setting_id || $box->pcs_quantity !== $item->pcs_per_box) {
                        return false;
                    }

                    $owner = $box->customerReservation ? (int) $box->customerReservation->export_customer_id : null;
                    if ($owner === $proposal['customer_id']) {
                        return true;
                    }
                    if ($owner === null && $commitment->automatic_general_stock
                        && in_array($proposal['automatic_stock_source'], [ExportDeliveryPlan::STOCK_SOURCE_GENERAL, ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL], true)) {
                        return true;
                    }
                    $exception = $exceptions->get($commitment->id);

                    return ! $recipientChanged && $exception && $exception->identity_cycle === $box->identity_cycle
                        && $exception->export_customer_id === $owner;
                })->sortBy(fn ($box) => [$box->placed_at ? 0 : ($this->fulfillment->requiresReturn($box) ? 1 : 2),
                    $box->first_received_at?->toJSON(), $box->id])->take($quantity)->values();
            }
            $keptIds = $keep->pluck('id')->flip();
            $discard = $existing->reject(fn ($box) => $keptIds->has($box->id));
            $selected = $selected->concat($discard);
            foreach ($discard as $commitment) {
                $affected[] = $items->get($commitment->export_planned_pallet_item_id)->export_planned_pallet_id;
            }
            $remaining = $quantity - $keep->count();
            $reserved = $keep->countBy('export_planned_pallet_item_id');
            $counts = [];
            foreach ($rows as $item) {
                $kept = $reserved->get($item->id, 0);
                $unreserved = min(max(0, $remaining), max(0, $item->box_quantity - $kept));
                $counts[$item->id] = $kept + $unreserved;
                $remaining -= $unreserved;
            }
            $targetPallet = $preferred ?: ($rows->last()?->export_planned_pallet_id ?? $pallets->last()->id);
            foreach ($rows as $item) {
                $count = $counts[$item->id];
                if ($remaining > 0 && $item->export_planned_pallet_id === $targetPallet) {
                    $count += $remaining;
                    $remaining = 0;
                }
                $targets[$item->export_planned_pallet_id][] = ['item' => $item, 'quantity' => $count];
                if ($count !== $item->box_quantity) {
                    $affected[] = $item->export_planned_pallet_id;
                    $changes[] = ['pallet_id' => $item->export_planned_pallet_id, 'part' => $item->part_number,
                        'pcs' => $item->pcs_per_box, 'before' => $item->box_quantity, 'after' => $count];
                }
            }
            if ($remaining > 0) {
                $item = $pallets->get($targetPallet)->items()->make([
                    'part_setting_id' => $new['part_setting_id'], 'part_number' => $new['part_number'], 'pcs_per_box' => $new['pcs_per_box'],
                ]);
                $targets[$targetPallet][] = ['item' => $item, 'quantity' => $remaining];
                $affected[] = $targetPallet;
                $changes[] = ['pallet_id' => $targetPallet, 'part' => $item->part_number,
                    'pcs' => $item->pcs_per_box, 'before' => 0, 'after' => $remaining];
            }
        }
        if ($recipientChanged) {
            $affected = array_merge($affected, $pallets->keys()->all());
        }
        $affected = array_values(array_unique($affected));
        sort($affected);
        $blocks = [];
        foreach ($pallets->only($affected) as $pallet) {
            try {
                $this->fulfillment->contents($pallet);
            } catch (ValidationException $error) {
                $blocks[$pallet->id] = $error->getMessage();
            }
        }
        $returns = $selected->filter($this->fulfillment->requiresReturn(...))->values();
        $returnIds = $returns->pluck('id')->flip();
        $released = $selected->reject(fn ($box) => $returnIds->has($box->id))->values();
        $fingerprint = hash('sha256', json_encode([
            $delivery->revision, $plan->revision, $this->proposalHash($proposal), $affected, $changes, $blocks,
            $pallets->only($affected)->map(fn ($pallet) => [$pallet->fulfillment_revision, $pallet->master_location_id])->all(),
            $selected->map(fn ($f) => [$f->id, $f->allocation_notice_id, $f->placed_at?->toJSON(), $f->picking_started_at?->toJSON(),
                $f->picking_verified_at?->toJSON(), (bool) $f->merge_pending_verification, $f->stockBox?->revision, $f->stockBox?->current_pallet_id])->all(),
        ], JSON_THROW_ON_ERROR));

        $selectedIds = $selected->pluck('id')->flip();
        $retained = $commitments->reject(fn ($box) => $selectedIds->has($box->id));

        return compact('pallets', 'targets', 'affected', 'changes', 'blocks', 'selected', 'returns', 'released', 'fingerprint', 'recipientChanged', 'sourceChanged', 'retained');
    }

    public function proposalHash(array $proposal): string
    {
        return hash('sha256', json_encode(\Illuminate\Support\Arr::sortRecursive($proposal), JSON_THROW_ON_ERROR));
    }

    public function stage(ExportDeliveryPlan $delivery, array $data, array $proposal, array $impact, User $actor, ?string $hash): void
    {
        $this->closePending($delivery, 'superseded');
        $record = $delivery->pendingRevision()->create([
            'requested_by' => $actor->id, 'request_token' => $data['request_token'] ?? null, 'request_hash' => $hash,
            'status' => 'pending', 'payload' => $data, 'proposal' => $proposal,
        ]);
        $record->pallets()->attach($impact['affected']);
        foreach ($impact['pallets']->only($impact['affected']) as $pallet) {
            $pallet->update(['ready_at' => null, 'ready_by' => null, 'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
        }
        AuditService::record('export_delivery_plan', 'revision_pending', 'ExportDeliveryPlan', $delivery->id, $actor->id,
            [], ['revision_id' => $record->id, 'affected_pallet_ids' => $impact['affected'], 'proposal' => $proposal,
                'physical_box_ids' => $impact['returns']->pluck('box_number')->all()],
            'Usulan revisi delivery tersimpan dan menunggu penyesuaian pallet.');
    }

    public function closePending(ExportDeliveryPlan $delivery, string $status): void
    {
        $delivery->pendingRevision()->update(['status' => $status]);
    }

    /** Caller holds the inventory mutex. Update only the affected pallet rows. */
    public function apply(ExportDeliveryPlan $delivery, ExportPalletPlan $plan, array $impact, ?string $destination, User $actor): void
    {
        $oldNotice = ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)->where('plan_revision', $plan->revision)
            ->whereNull('acknowledged_at')->first();
        $before = $plan->only(['revision', 'delivery_revision', 'status']);
        $reusable = [];
        foreach ($impact['pallets']->only($impact['affected']) as $pallet) {
            $pallet->update(['ready_at' => null, 'ready_by' => null, 'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
        }
        $returns = $impact['returns']->keyBy('id');
        foreach ($impact['selected'] as $commitment) {
            $this->fulfillment->releaseBox($commitment, $returns->has($commitment->id) ? $destination : null, $actor, $reusable);
        }
        if ($impact['recipientChanged']) {
            foreach ($impact['retained'] as $commitment) {
                app(ExportCustomerStockPolicy::class)->closeException($commitment);
            }
        }
        foreach ($impact['pallets']->only($impact['affected']) as $pallet) {
            foreach ($impact['targets'][$pallet->id] ?? [] as ['item' => $item, 'quantity' => $count]) {
                if ($count === 0) {
                    $item->delete();
                } elseif ($item->box_quantity !== $count) {
                    $item->fill(['box_quantity' => $count])->save();
                    $this->fulfillment->closeExcessReplacements($item);
                }
            }
            if (! $pallet->items()->exists()) {
                $this->fulfillment->retireEmptyPallet($pallet);
            }
        }
        $plan->update(['revision' => $plan->revision + 1, 'delivery_revision' => $delivery->revision, 'updated_by' => $actor->id]);
        if ($oldNotice) {
            $oldNotice->update(['plan_revision' => $plan->revision]);
        }
        $this->fillWaiting($delivery, $plan, $oldNotice, $actor, $impact['sourceChanged'] ? $impact['pallets']->keys()->all() : $impact['affected']);
        AuditService::record('export_pallet_plan', 'delivery_revised', 'ExportPalletPlan', $plan->id, $actor->id,
            $before, $plan->only(['revision', 'delivery_revision', 'status']) + ['affected_pallet_ids' => $impact['affected']],
            'Perencanaan pallet disesuaikan mengikuti revisi rencana delivery.');
    }

    private function fillWaiting(ExportDeliveryPlan $delivery, ExportPalletPlan $plan, ?ExportStockAllocationNotice $notice, User $actor, array $palletIds): void
    {
        $allocator = app(ExportStockAllocationService::class);
        $notices = app(ExportStockAllocationNoticeService::class);
        $pallets = $plan->pallets()->whereKey($palletIds)->whereNull('ready_at')
            ->whereNotIn('id', ExportPickingIssue::open()->whereNotNull('export_planned_pallet_id')->select('export_planned_pallet_id'))
            ->with('palletPlan.deliveryPlan')->get();
        foreach ($pallets as $pallet) {
            $changes = [];
            foreach ($pallet->items()->withCount(['fulfillmentBoxes', 'pendingReplacements'])->get() as $item) {
                $need = $item->box_quantity - $item->fulfillment_boxes_count - $item->pending_replacements_count;
                if ($need <= 0) {
                    continue;
                }
                $candidates = $allocator->revisionCandidates($pallet, $item->part_setting_id, $item->pcs_per_box, $need);
                if ($candidates->isNotEmpty()) {
                    $changes[ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box)] = ['candidates' => $candidates];
                }
            }
            if ($changes) {
                $notice ??= $notices->create($plan, $actor);
                $allocator->reserveRevision($delivery, $pallet, $changes, $actor, $notice);
            }
        }
    }
}
