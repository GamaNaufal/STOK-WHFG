<?php

namespace Tests\Concerns;

use App\Models\ExportMasterLocation;
use App\Models\ExportPalletPlan;
use App\Models\ExportPlannedPalletItem;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\ExportStockMovement;
use App\Models\ExportStockPallet;
use App\Models\User;
use App\Services\ExportCustomerStockPolicy;
use App\Services\ExportInventoryService;
use App\Services\ExportStockAllocationNoticeService;
use App\Services\ExportStockAllocationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait SeedsExistingExportStock
{
    /** Model a FIFO review created by the former planning workflow. */
    private function seedLegacyExportReview(ExportPalletPlan $plan, User $actor): ExportStockAllocationNotice
    {
        return app(ExportInventoryService::class)->transaction(function () use ($plan, $actor) {
            $notice = app(ExportStockAllocationNoticeService::class)->create($plan, $actor);
            $automatic = ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)
                ->where('automatic_preparation', true)->where('plan_revision', $plan->revision)->first();
            $automatic?->boxes()->update(['allocation_notice_id' => $notice->id, 'picking_required' => false]);
            app(ExportStockAllocationService::class)->allocate($actor, notice: $notice);

            return $notice;
        });
    }

    /** Seed an in-flight commitment initially created while the box was still in receiving. */
    private function seedLegacyExportCommitment(ExportStockBox $box, User $actor): ExportStockBox
    {
        if ($box->fulfillment()->exists()) {
            return $box->refresh();
        }
        $policy = app(ExportCustomerStockPolicy::class);
        $items = ExportPlannedPalletItem::where('part_setting_id', $box->part_setting_id)->where('pcs_per_box', $box->pcs_quantity)
            ->whereHas('pallet.palletPlan', fn ($query) => $query->where('status', 'final')->whereNull('completed_at')->whereHas('deliveryPlan'))
            ->with(['pallet.palletPlan.deliveryPlan'])->withCount('fulfillmentBoxes')->get()
            ->sortBy(fn ($item) => [$item->pallet->palletPlan->deliveryPlan->delivery_deadline->toDateString(),
                $item->pallet->palletPlan->export_delivery_plan_id, $item->pallet->position]);
        foreach ($items as $item) {
            $delivery = $item->pallet->palletPlan->deliveryPlan;
            if ($item->fulfillment_boxes_count < $item->box_quantity
                && $policy->automaticCandidates(ExportStockBox::whereKey($box->id), $delivery)->exists()) {
                app(ExportStockAllocationService::class)->reserve($delivery, $item->pallet, $item, $box, $actor, null, automatic: true);
                break;
            }
        }

        return $box->refresh();
    }

    /** Seed inventory already spread across locations before compulsory placement. */
    private function storeExistingExportBoxes(Collection $boxes, User $actor, ExportMasterLocation|ExportStockPallet $destination): ExportStockPallet
    {
        return DB::transaction(function () use ($boxes, $actor, $destination) {
            $pallet = $destination instanceof ExportStockPallet ? $destination : ExportStockPallet::create([
                'master_location_id' => $destination->id, 'initial_location_id' => $destination->id,
                'location_code' => $destination->code, 'created_by' => $actor->id,
            ]);
            $pallet->location->update(['is_occupied' => true]);
            foreach ($boxes as $box) {
                $box->refresh();
                ExportStockMovement::create(['export_stock_box_id' => $box->id, 'request_token' => (string) Str::uuid(),
                    'request_hash' => hash('sha256', 'existing-stock-fixture-'.$box->id),
                    'to_pallet_id' => $pallet->id, 'to_location_code' => $pallet->location_code,
                    'placed_by' => $actor->id, 'placed_at' => now()]);
                $box->update(['state' => 'stored', 'current_pallet_id' => $pallet->id, 'revision' => $box->revision + 1,
                    'stored_at' => now(), 'stored_by' => $actor->id]);
            }

            return $pallet;
        });
    }
}
