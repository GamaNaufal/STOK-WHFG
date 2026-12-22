<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportDeliveryRevision;
use App\Models\ExportFulfillmentBox;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class ExportDeliveryPlacementQueue
{
    public function deliveries(?int $deliveryId): LengthAwarePaginator
    {
        return ExportDeliveryPlan::whereHas('palletPlan', fn ($query) => $query
            ->whereNull('completed_at')->where('status', '<>', 'cancelled')
            ->where(fn ($plan) => $plan->where('status', 'final')
                ->orWhereHas('pallets', fn ($pallet) => $pallet->whereNotNull('confirmed_at'))))
            ->when($deliveryId, fn ($query) => $query->whereKey($deliveryId))
            ->with(['palletPlan.pallets.items' => fn ($query) => $query->withCount('fulfillmentBoxes')])
            ->orderBy('delivery_deadline')->orderBy('id')->paginate(12)->withQueryString();
    }

    public function entries(EloquentCollection $deliveries): Collection
    {
        $palletIds = $deliveries->flatMap(fn ($delivery) => $delivery->palletPlan->pallets->modelKeys());
        $pending = ExportFulfillmentBox::whereNull('placed_at')->whereHas('stockBox')
            ->whereHas('plannedItem', fn ($query) => $query->whereIn('export_planned_pallet_id', $palletIds))
            ->with(['plannedItem.pallet', 'allocationNotice', 'stockBox'])->get()->groupBy(fn ($box) => $box->plannedItem->export_planned_pallet_id);
        $held = ExportDeliveryRevision::heldPalletIds()->pluck('h.pallet_id')->flip();
        $partIds = $deliveries->flatMap(fn ($delivery) => $delivery->palletPlan->pallets->flatMap(fn ($pallet) => $pallet->items->pluck('part_setting_id')))
            ->unique()->values()->all();
        $customerStockEnabled = app(ExportCustomerStockPolicy::class)->ready();
        if ($customerStockEnabled) {
            $deliveries->loadMissing('customerLink');
        }
        $stock = app(ExportStockAllocationService::class)->placementStockCounts($partIds);

        return $deliveries->map(function ($delivery) use ($pending, $held, $stock, $customerStockEnabled) {
            $plan = $delivery->palletPlan;
            $owner = $customerStockEnabled ? (int) $delivery->customerLink?->export_customer_id : 0;
            $owners = match ($delivery->automaticStockSource()) {
                ExportDeliveryPlan::STOCK_SOURCE_GENERAL => [0],
                ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL => [$owner, 0],
                default => [$owner],
            };
            $pallets = $plan->pallets->filter(fn ($pallet) => $pallet->isConfirmedFor($delivery, $plan))
                ->map(function ($pallet) use ($pending, $held, $stock, $owners) {
                $paused = $held->has($pallet->id);
                $required = $pallet->items->sum('box_quantity');
                $reserved = $pallet->items->sum(fn ($item) => min($item->box_quantity, $item->fulfillment_boxes_count));
                $available = $reserved;
                if (! $paused && ! $pallet->ready_at) {
                    foreach ($pallet->items as $item) {
                        $remaining = max(0, $item->box_quantity - $item->fulfillment_boxes_count);
                        if ($remaining > 0) {
                            $key = ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box);
                            $matchingStock = $stock->get($key, collect())->filter(fn ($group) =>
                                in_array((int) ($group->export_customer_id ?? 0), $owners, true)
                                && ($group->export_planned_pallet_id === null || (int) $group->export_planned_pallet_id === $pallet->id));
                            $available += min($remaining, $matchingStock->sum('box_count'));
                        }
                    }
                }
                $tasks = $pending->get($pallet->id, collect())->groupBy(fn ($box) => $box->allocation_notice_id ?? 0)
                    ->map(function ($boxes) use ($paused, $required, $reserved) {
                        $notice = $boxes->first()->allocationNotice;
                        $started = $boxes->whereNotNull('picking_started_at')->isNotEmpty();
                        $fingerprint = null;
                        if (! $paused && $notice?->acknowledged_at && (! $notice->automatic_preparation || $required === $reserved)
                            && $boxes->whereNull('picking_started_at')->isNotEmpty()) {
                            $rows = $boxes->filter(fn ($box) => $box->stockBox?->current_pallet_id !== null);
                            $fingerprint = $rows->isEmpty() ? null : app(ExportPickingService::class)->startFingerprint($rows);
                        }

                        return ['notice' => $notice, 'count' => $boxes->count(), 'started' => $started, 'fingerprint' => $fingerprint];
                    })->values();

                return compact('pallet', 'paused', 'required', 'reserved', 'available', 'tasks');
            });

            return ['delivery' => $delivery, 'pallets' => $pallets, 'count' => $pallets->sum(fn ($row) => $row['tasks']->count())];
        });
    }
}
