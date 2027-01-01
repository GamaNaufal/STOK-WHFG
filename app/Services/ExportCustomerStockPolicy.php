<?php

namespace App\Services;

use App\Models\{ExportBoxCustomerReservation, ExportCustomerStockException, ExportDeliveryCustomerLink, ExportDeliveryPlan, ExportFulfillmentBox, ExportPlannedPalletItem, ExportStockBox};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ExportCustomerStockPolicy
{
    public function ready(): bool
    {
        $attributes = request()->attributes;
        $key = 'whfg.export_customer_schema';
        if (! $attributes->has($key)) {
            $attributes->set($key, Schema::hasTable('export_customer_stock_requests'));
        }

        return $attributes->get($key);
    }

    public function ownerId(ExportStockBox $box): ?int
    {
        return $this->ready() ? ExportBoxCustomerReservation::where('export_stock_box_id', $box->id)->value('export_customer_id') : null;
    }

    public function customerId(?ExportDeliveryPlan $delivery): ?int
    {
        if (! $delivery) return null;
        return $this->ready() ? ExportDeliveryCustomerLink::where('export_delivery_plan_id', $delivery->id)->value('export_customer_id') : null;
    }

    public function candidates(Builder $query, ?int $customerId): Builder
    {
        if (! $this->ready()) return $query;

        return $customerId === null
            ? $query->whereDoesntHave('customerReservation')
            : $query->whereHas('customerReservation', fn ($r) => $r->where('export_customer_id', $customerId));
    }

    public function automaticCandidates(Builder $query, ?ExportDeliveryPlan $delivery): Builder
    {
        $source = $delivery?->automaticStockSource();
        $customerId = $source === ExportDeliveryPlan::STOCK_SOURCE_GENERAL ? null : $this->customerId($delivery);
        if ($source !== ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL || $customerId === null) {
            return $this->candidates($query, $customerId);
        }

        return $query->where(fn (Builder $box) => $box
            ->whereHas('customerReservation', fn ($reservation) => $reservation->where('export_customer_id', $customerId))
            ->orWhereDoesntHave('customerReservation'))
            ->reorder()->orderByDesc(ExportBoxCustomerReservation::query()->selectRaw('COUNT(*)')
                ->whereColumn('export_stock_box_id', 'export_stock_boxes.id'))
            ->orderBy('first_received_at')->orderBy('id');
    }

    public function assertForItem(ExportStockBox $box, ExportPlannedPalletItem $item, ?int $fulfillmentId = null, bool $automaticGeneralStock = false): void
    {
        if (! $this->ready()) return;
        $owner = $this->ownerId($box);
        $item->loadMissing('pallet.palletPlan.deliveryPlan');
        $delivery = $item->pallet->palletPlan->deliveryPlan;
        $customerId = $this->customerId($delivery);
        if ($owner === $customerId) return;
        if ($automaticGeneralStock && $owner === null && $delivery->allowsAutomaticGeneralStock()) return;
        $exception = ExportCustomerStockException::where('export_stock_box_id', $box->id)
            ->where('export_customer_id', $owner)->where('export_delivery_plan_id', $delivery->id)
            ->where('export_planned_pallet_item_id', $item->id)->where('identity_cycle', $box->identity_cycle)
            ->where('status', 'active')->first();
        if ($exception && ($fulfillmentId ? (int) $exception->fulfillment_id === $fulfillmentId : $exception->fulfillment_id === null)) return;
        if ($customerId === null) {
            throw ValidationException::withMessages(['customer' => 'Delivery customer Umum memerlukan pengecualian untuk memakai box milik customer lain.']);
        }
        if ($owner === null) {
            throw ValidationException::withMessages(['customer' => 'Box '.$box->box_number.' masih berstatus Umum. Tinjau alokasi di Stok Ekspor, Reservasi Customer.']);
        }
        throw ValidationException::withMessages(['customer' => 'Box '.$box->box_number.' direservasi untuk customer lain. Gunakan pengecualian khusus delivery ini.']);
    }

    public function assertCommitment(ExportFulfillmentBox $commitment): void
    {
        $commitment->loadMissing('plannedItem.pallet.palletPlan.deliveryPlan');
        if ($commitment->export_stock_box_id && ($box = ExportStockBox::find($commitment->export_stock_box_id))) {
            $this->assertForItem($box, $commitment->plannedItem, $commitment->id, (bool) $commitment->automatic_general_stock);
        }
    }

    public function closeException(ExportFulfillmentBox $commitment, string $status = 'cancelled'): void
    {
        if (! $this->ready()) return;
        $exception = ExportCustomerStockException::where('fulfillment_id', $commitment->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $exception) return;
        $before = $exception->toArray();
        $exception->update(['status' => $status, 'revision' => $exception->revision + 1]);
        $actor = auth()->id() ?: $exception->authorized_by;
        $box = ExportStockBox::withTrashed()->findOrFail($exception->export_stock_box_id);
        app(ExportCustomerReservationService::class)->event($box, 'exception_'.$status, $actor, $before, $exception->toArray(), $exception->reason);
    }
}
