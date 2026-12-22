<?php

namespace App\Http\Controllers;

use App\Models\{ExportDeliveryPlan, ExportStockPallet};
use App\Services\ExportPalletPrintService;

class ExportPalletPrintController extends Controller
{
    public function __construct(private readonly ExportPalletPrintService $printer) {}

    private function plannedReturnUrl(ExportDeliveryPlan $delivery): string
    {
        return match (true) {
            auth()->user()->canAccess('export_fulfillment') => route('export.fulfillment.show', $delivery),
            auth()->user()->canAccess('export_stock_view') => route('export.stock.index', ['mode' => 'pallet']),
            auth()->user()->canAccess('export_stock_input') => route('export.receiving.index'),
            default => route('export.pallet-plans.show', $delivery),
        };
    }

    public function plannedDetails(ExportDeliveryPlan $deliveryPlan, int $pallet, ExportPlanPrintController $plans)
    {
        return $plans->pallets($deliveryPlan, $pallet, $this->plannedReturnUrl($deliveryPlan), showOperationalDetails: true);
    }

    public function plannedLabel(ExportDeliveryPlan $deliveryPlan, int $pallet)
    {
        return $this->label($this->printer->planned($deliveryPlan, $pallet), $this->plannedReturnUrl($deliveryPlan));
    }

    public function physicalDetails(ExportStockPallet $physical, ExportPlanPrintController $plans)
    {
        $context = $this->printer->physical($physical);
        $returnUrl = route('export.stock.pallet-boxes', ['pallet' => $physical->id, 'mode' => 'pallet']);
        if ($context['planned']) {
            return $plans->pallets($context['delivery'], $context['planned']->id, $returnUrl, showOperationalDetails: true);
        }
        $items = $physical->boxes()->with('fulfillment.plannedItem.pallet.palletPlan.deliveryPlan.items')
            ->orderBy('part_number')->orderBy('id')->get()->map(function ($box) {
                $delivery = $box->fulfillment?->plannedItem?->pallet?->palletPlan?->deliveryPlan;
                $item = $delivery?->items->firstWhere('part_setting_id', $box->part_setting_id);

                return ['label_number' => $box->part_number, 'part_number' => $item?->printPartNumber($box->part_number) ?? $box->part_number,
                    'pcs_per_box' => $box->pcs_quantity];
            })->groupBy(fn ($item) => json_encode($item, JSON_THROW_ON_ERROR))
            ->map(fn ($boxes) => (object) ($boxes->first() + ['box_quantity' => $boxes->count()]));

        return response()->view('export.print.spare-pallet', $context + [
            'items' => $items, 'boxCount' => $items->sum('box_quantity'),
            'totalPcs' => $items->sum(fn ($item) => $item->box_quantity * $item->pcs_per_box),
            'returnUrl' => $returnUrl, 'printedAt' => now(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function physicalLabel(ExportStockPallet $physical)
    {
        return $this->label($this->printer->physical($physical), route('export.stock.pallet-boxes', ['pallet' => $physical->id, 'mode' => 'pallet']));
    }

    private function label(array $context, string $returnUrl)
    {
        return response()->view('export.print.pallet-location-label', $context + ['returnUrl' => $returnUrl, 'printedAt' => now()])
            ->header('Cache-Control', 'private, no-store');
    }
}
