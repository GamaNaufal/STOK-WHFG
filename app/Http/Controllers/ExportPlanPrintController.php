<?php

namespace App\Http\Controllers;

use App\Models\{ExportDeliveryPlan, ExportPalletPlan};

class ExportPlanPrintController extends Controller
{
    private function finalized(ExportDeliveryPlan $delivery): ExportPalletPlan
    {
        return app(\App\Services\ExportPalletPrintService::class)->finalized($delivery);
    }

    public function delivery(ExportDeliveryPlan $deliveryPlan)
    {
        $this->finalized($deliveryPlan);
        $deliveryPlan->load('items');
        return response()->view('export.print.delivery', [
            'delivery' => $deliveryPlan, 'addressLines' => $this->addressLines($deliveryPlan),
            'returnUrl' => route('export.delivery-plans.show', $deliveryPlan),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pallets(ExportDeliveryPlan $deliveryPlan, ?int $pallet = null, ?string $returnUrl = null)
    {
        $planning = $this->finalized($deliveryPlan);
        $palletOrder = $planning->pallets()->pluck('id')->flip()->map(fn ($index) => $index + 1);
        $pallets = $planning->pallets()->with('items', 'fulfillmentBoxes')->when($pallet !== null, fn ($q) => $q->whereKey($pallet))->get();
        $physicalPallets = \App\Models\ExportStockPallet::whereIn('export_planned_pallet_id', $pallets->modelKeys())
            ->whereNull('retired_at')->get()->keyBy('export_planned_pallet_id');
        abort_if($pallets->isEmpty(), 404);
        return response()->view('export.print.pallets', [
            'delivery' => $deliveryPlan, 'planning' => $planning, 'pallets' => $pallets, 'printedAt' => now(),
            'deliveryItems' => $deliveryPlan->items->keyBy('part_setting_id'),
            'palletOrder' => $palletOrder, 'addressLines' => $this->addressLines($deliveryPlan),
            'physicalPallets' => $physicalPallets,
            'returnUrl' => $returnUrl ?? route('export.pallet-plans.show', $deliveryPlan),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function addressLines(ExportDeliveryPlan $delivery): array
    {
        $delivery->loadMissing('customerLink.customer');

        return app(\App\Support\ExportWarehouseAddress::class)->printLines($delivery->customerLink?->customer?->warehouse_address);
    }
}
