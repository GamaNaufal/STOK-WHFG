<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExportPalletReturn extends Model
{
    protected $guarded = ['id'];

    public function delivery()
    {
        return $this->belongsTo(ExportDeliveryPlan::class, 'export_delivery_plan_id');
    }

    public function box()
    {
        return $this->belongsTo(ExportStockBox::class, 'export_stock_box_id');
    }

    public function originalPallet()
    {
        return $this->belongsTo(ExportStockPallet::class, 'original_pallet_id');
    }
}
