<?php

namespace App\Services;

use App\Models\ExportCustomerStockException;
use App\Models\ExportDeliveryRevision;
use App\Models\ExportFulfillmentBox;
use App\Models\ExportPickingIssue;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ExportLegacyGeneralAllocationService
{
    public function pending(): Builder
    {
        return ExportFulfillmentBox::query()
            ->where('automatic_general_stock', false)
            ->whereHas('stockBox', fn ($box) => $box->whereIn('state', ['received', 'stored'])
                ->whereDoesntHave('customerReservation'))
            ->whereHas('plannedItem.pallet.palletPlan', fn ($plan) => $plan->whereNull('completed_at')
                ->where('status', '!=', 'cancelled')->whereHas('deliveryPlan.customerLink')
                ->whereNotExists(ExportCustomerStockException::query()->selectRaw('1')
                    ->whereNull('export_customer_id')->where('status', 'active')
                    ->whereColumn('fulfillment_id', 'export_fulfillment_boxes.id')
                    ->whereColumn('export_stock_box_id', 'export_fulfillment_boxes.export_stock_box_id')
                    ->whereColumn('export_planned_pallet_item_id', 'export_fulfillment_boxes.export_planned_pallet_item_id')
                    ->whereColumn('identity_cycle', 'export_fulfillment_boxes.identity_cycle')
                    ->whereColumn('export_delivery_plan_id', 'export_pallet_plans.export_delivery_plan_id')));
    }

    public function resolve(int $commitmentId, array $data, User $actor): array
    {
        abort_unless($actor->canAccess('export_stock_customer_manage'), 403);
        $reservations = app(ExportCustomerReservationService::class);

        return $reservations->request($data['request_token'], 'legacy_general_allocation',
            $data + ['commitment_id' => $commitmentId], $actor, function () use ($commitmentId, $data, $actor, $reservations) {
                $commitment = $this->pending()->with(['stockBox.currentPallet', 'plannedItem.pallet.palletPlan.deliveryPlan.customerLink'])
                    ->whereKey($commitmentId)->lockForUpdate()->first();
                if (! $commitment) {
                    throw ValidationException::withMessages(['allocation' => 'Alokasi sudah berubah atau ditinjau. Muat ulang daftar.']);
                }
                $box = $commitment->stockBox;
                $pallet = $commitment->plannedItem->pallet;
                ExportDeliveryRevision::assertPalletAvailable($pallet->id);
                $delivery = $pallet->palletPlan->deliveryPlan;
                if ($box->revision !== (int) $data['box_revision'] || $pallet->fulfillment_revision !== (int) $data['pallet_revision']) {
                    throw ValidationException::withMessages(['allocation' => 'Stok atau pallet berubah. Tinjau lagi posisi dan status box.']);
                }
                $reason = trim($data['reason']);
                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => 'Alasan tinjauan wajib diisi.']);
                }
                $before = ['commitment_id' => $commitment->id, 'delivery_id' => $delivery->id,
                    'plan_code' => $delivery->plan_code, 'location' => $box->currentPallet?->location_code];

                if ($data['decision'] === 'keep') {
                    $verified = app(ExportPickingService::class)->verified($commitment);
                    $reservations->attach($box, $delivery->customerLink->export_customer_id, $actor, $reason, allowInactive: true);
                    $box->increment('revision');
                    if ($verified) $commitment->update(['picking_verified_revision' => $box->revision]);
                    $reservations->event($box, 'legacy_retained', $actor->id, $before,
                        $before + ['customer_id' => $delivery->customerLink->export_customer_id], $reason);
                } else {
                    if (ExportPickingIssue::open()->where(fn ($q) => $q->where('export_planned_pallet_id', $pallet->id)
                        ->orWhere('box_number', $box->box_number))->exists()) {
                        throw ValidationException::withMessages(['allocation' => 'Selesaikan issue picking dan pengembalian sebelum melepas box.']);
                    }
                    $revision = app(ExportFulfillmentRevisionService::class);
                    $destination = null;
                    if ($revision->requiresReturn($commitment)) {
                        abort_unless($actor->canAccess('export_fulfillment_revise'), 403);
                        if (empty($data['return_confirmed']) || empty($data['destination'])) {
                            throw ValidationException::withMessages(['destination' => 'Pilih tujuan dan konfirmasikan pengembalian fisik sebelum melepas box.']);
                        }
                        $destination = $data['destination'];
                    }
                    $pallet->update(['ready_at' => null, 'ready_by' => null, 'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
                    $reusable = [];
                    $box = $revision->releaseBox($commitment, $destination, $actor, $reusable);
                    $reservations->event($box, 'legacy_released', $actor->id, $before,
                        ['commitment_id' => null, 'customer_id' => null, 'location' => $box->currentPallet?->location_code], $reason);
                    app(DeliveryAnnouncementService::class)->sync($delivery);
                }

                return ['decision' => $data['decision'], 'box_number' => $box->box_number];
            });
    }
}
