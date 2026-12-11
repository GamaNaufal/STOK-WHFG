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
        return $plans->pallets($deliveryPlan, $pallet, $this->plannedReturnUrl($deliveryPlan));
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
            return $plans->pallets($context['delivery'], $context['planned']->id, $returnUrl);
        }
        $items = $physical->boxes()->orderBy('part_number')->get()->groupBy(fn ($box) => $box->part_number.'|'.$box->pcs_quantity)
            ->map(fn ($boxes) => (object) ['part_number' => $boxes->first()->part_number,
                'pcs_per_box' => $boxes->first()->pcs_quantity, 'box_quantity' => $boxes->count()]);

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
