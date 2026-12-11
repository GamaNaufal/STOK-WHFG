<?php

namespace App\Services;

use App\Models\{ExportDeliveryPlan, ExportPalletPlan, ExportStockPallet};

class ExportPalletPrintService
{
    public function finalized(ExportDeliveryPlan $delivery): ExportPalletPlan
    {
        abort_if($delivery->pendingRevision()->exists(), 409, 'Cetak ulang setelah penyesuaian revisi selesai.');
        $delivery->load('palletPlan.finalizedBy');
        abort_unless($delivery->palletPlan?->isFinalFor($delivery), 409,
            'Cetak tersedia setelah perencanaan pallet difinalisasi sesuai revisi delivery terbaru.');

        return $delivery->palletPlan;
    }

    public function planned(ExportDeliveryPlan $delivery, int $id): array
    {
        $plan = $this->finalized($delivery);
        $pallet = $plan->pallets()->findOrFail($id);
        $physical = ExportStockPallet::where('export_planned_pallet_id', $pallet->id)->whereNull('retired_at')->first();
        $order = $plan->pallets()->pluck('id')->flip();

        return ['physical' => $physical, 'planned' => $pallet, 'delivery' => $delivery,
            'ordinal' => $order->get($pallet->id) + 1, 'totalPallets' => $order->count(),
            'locationCode' => $physical?->location_code ?? $pallet->location_code];
    }

    public function physical(ExportStockPallet $physical): array
    {
        abort_if($physical->retired_at || ! $physical->master_location_id, 404);
        $physical->load('plannedPallet.palletPlan.deliveryPlan');
        if ($physical->export_planned_pallet_id) {
            $delivery = $physical->plannedPallet?->palletPlan?->deliveryPlan;
            abort_unless($delivery, 409, 'Hubungan pallet dan delivery perlu diperiksa.');

            return $this->planned($delivery, $physical->export_planned_pallet_id);
        }

        return ['physical' => $physical, 'planned' => null, 'delivery' => null,
            'ordinal' => null, 'totalPallets' => null, 'locationCode' => $physical->location_code];
    }
}
