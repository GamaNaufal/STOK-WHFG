<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ExportPlannedPallet extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['position' => 'integer', 'master_location_id' => 'integer',
        'fulfillment_revision' => 'integer', 'ready_at' => 'datetime', 'confirmed_at' => 'datetime', 'revision_open' => 'boolean'];
    public function readyBy() { return $this->belongsTo(User::class, 'ready_by'); }
    public function palletPlan() { return $this->belongsTo(ExportPalletPlan::class, 'export_pallet_plan_id'); }
    public function items() { return $this->hasMany(ExportPlannedPalletItem::class)->orderBy('id'); }
    public function location() { return $this->belongsTo(ExportMasterLocation::class, 'master_location_id'); }
    public function fulfillmentBoxes() { return $this->hasManyThrough(ExportFulfillmentBox::class, ExportPlannedPalletItem::class); }

    public function isConfirmedFor(ExportDeliveryPlan $delivery, ?ExportPalletPlan $plan = null): bool
    {
        $plan ??= $this->palletPlan;

        return (int) $this->export_pallet_plan_id === $plan->id
            && (int) $plan->export_delivery_plan_id === $delivery->id
            && $plan->delivery_revision === $delivery->revision && ! $plan->completed_at
            && $delivery->status !== 'cancelled' && $plan->status !== 'cancelled'
            && ($plan->status === 'final' || $this->confirmed_at !== null);
    }

    public function scopeConfirmedForPlacement(Builder $query): Builder
    {
        return $query->whereHas('palletPlan', fn ($plan) => $plan->currentForPlacement()
            ->where(fn ($active) => $active->where('status', 'final')->orWhereNotNull('export_planned_pallets.confirmed_at')));
    }
}
