<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ExportDamagedBoxReplacement extends Model
{
    protected $fillable = ['damaged_box_id', 'item_id', 'replacement_box_id'];

    public function item() { return $this->belongsTo(ExportPlannedPalletItem::class); }
    public function damagedBox() { return $this->belongsTo(ExportStockBox::class)->withTrashed(); }
    public function replacementBox() { return $this->belongsTo(ExportStockBox::class)->withTrashed(); }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNotNull('item_id')->whereNull('replacement_box_id')->whereNull('cancelled_at');
    }
}
