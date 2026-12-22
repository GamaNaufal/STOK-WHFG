<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ExportNotFullRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['preparation' => 'array', 'revision' => 'integer', 'required_boxes' => 'integer', 'pcs_quantity' => 'integer', 'fixed_qty' => 'integer', 'approved_at' => 'datetime'];

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'pending' => 'Menunggu persetujuan',
            'approved' => 'Disetujui',
            'rejected' => 'Ditolak',
            'cancelled' => 'Dibatalkan',
            default => 'Riwayat lama',
        };
    }

    public function getRequestTypeLabelAttribute(): string
    {
        return match ($this->request_type) {
            'supplement' => 'Pelengkap',
            'additional' => 'Tambahan Order',
            default => 'Riwayat lama',
        };
    }

    public function delivery()
    {
        return $this->belongsTo(ExportDeliveryPlan::class, 'export_delivery_plan_id')->withTrashed();
    }

    public function item()
    {
        return $this->belongsTo(ExportDeliveryPlanItem::class, 'export_delivery_plan_item_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function stockBox()
    {
        return $this->belongsTo(ExportStockBox::class, 'export_stock_box_id')->withTrashed();
    }
}
