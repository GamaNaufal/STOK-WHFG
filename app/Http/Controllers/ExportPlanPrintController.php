<?php

namespace App\Http\Controllers;

use App\Models\{ExportDeliveryPlan, ExportPalletPlan};
use Illuminate\Support\Facades\Validator;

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

    public function pallets(ExportDeliveryPlan $deliveryPlan, ?int $pallet = null, ?string $returnUrl = null, bool $showOperationalDetails = false)
    {
        $planning = $showOperationalDetails ? $this->finalized($deliveryPlan) : $this->planForPalletPrint($deliveryPlan);
        $allPallets = $planning->pallets()->get();
        $palletOrder = $allPallets->pluck('id')->flip()->map(fn ($index) => $index + 1);
        $pallets = $pallet === null ? $allPallets : $allPallets->where('id', $pallet);
        abort_if($pallets->isEmpty(), 404);
        if ($planning->status === 'draft') {
            $pallets = $pallets->filter(fn ($candidate) => $candidate->isConfirmedFor($deliveryPlan, $planning));
            abort_if($pallets->isEmpty(), 409, 'Cetak tersedia setelah pallet yang dipilih dikonfirmasi.');
        }
        $pallets = $pallets->values()->load(['items', 'fulfillmentBoxes']);
        $printNumbering = !$showOperationalDetails && $pallet !== null ? $this->customPalletNumbering() : null;
        $physicalPallets = $showOperationalDetails
            ? \App\Models\ExportStockPallet::whereIn('export_planned_pallet_id', $pallets->modelKeys())
                ->whereNull('retired_at')->get()->keyBy('export_planned_pallet_id')
            : null;
        return response()->view('export.print.pallets', [
            'delivery' => $deliveryPlan, 'planning' => $planning, 'pallets' => $pallets, 'printedAt' => now(),
            'deliveryItems' => $deliveryPlan->items->keyBy('part_setting_id'),
            'palletOrder' => $palletOrder, 'printNumbering' => $printNumbering,
            'addressLines' => $this->addressLines($deliveryPlan),
            'showOperationalDetails' => $showOperationalDetails, 'physicalPallets' => $physicalPallets,
            'returnUrl' => $returnUrl ?? route('export.pallet-plans.show', $deliveryPlan),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function planForPalletPrint(ExportDeliveryPlan $delivery): ExportPalletPlan
    {
        abort_if($delivery->pendingRevision()->exists(), 409, 'Cetak ulang setelah penyesuaian revisi selesai.');
        $planning = $delivery->palletPlan;
        abort_unless($planning && in_array($planning->status, ['draft', 'final'], true)
            && $planning->delivery_revision === $delivery->revision && $delivery->status !== 'cancelled', 409,
            'Cetak tersedia pada perencanaan yang sesuai dengan revisi delivery terbaru.');

        return $planning;
    }

    private function customPalletNumbering(): ?array
    {
        $query = request()->query();
        if (!array_key_exists('print_number', $query) && !array_key_exists('print_total', $query)) {
            return null;
        }

        $validation = Validator::make($query, [
            'print_number' => 'required|integer|min:1|max:9007199254740991|lte:print_total',
            'print_total' => 'required|integer|min:1|max:9007199254740991',
        ]);
        abort_if($validation->fails(), 422, 'Isi nomor dan total pallet dengan bilangan bulat positif. Nomor pallet tidak boleh melebihi total pallet.');

        return $validation->validated();
    }

    private function addressLines(ExportDeliveryPlan $delivery): array
    {
        $delivery->loadMissing('customerLink.customer');

        return app(\App\Support\ExportWarehouseAddress::class)->printLines($delivery->customerLink?->customer?->warehouse_address);
    }
}
