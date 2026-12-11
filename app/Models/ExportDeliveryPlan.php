<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExportDeliveryPlan extends Model
{
    public const STOCK_SOURCE_DEFAULT = 'default';
    public const STOCK_SOURCE_CUSTOMER = 'customer';
    public const STOCK_SOURCE_GENERAL = 'general';
    public const STOCK_SOURCE_CUSTOMER_THEN_GENERAL = 'customer_then_general';

    public function customerLink() { return $this->hasOne(ExportDeliveryCustomerLink::class); }

    use SoftDeletes;
    use \App\Models\Concerns\ClaimsDeliveryPlanCode;

    protected static function booted(): void
    {
        static::saving(function (self $plan) {
            $plan->plan_code=\App\Support\DeliveryPlanCode::normalize($plan->plan_code);
            if ($plan->plan_code==='') throw \Illuminate\Validation\ValidationException::withMessages(['plan_code'=>'Kode rencana delivery wajib diisi.']);
            $owner=\Illuminate\Support\Facades\DB::table('export_delivery_plan_codes')->where('code',$plan->plan_code)->value('export_delivery_plan_id');
            if ($owner!==null && (int)$owner!==(int)$plan->id) throw \Illuminate\Validation\ValidationException::withMessages(['plan_code'=>'Kode rencana delivery sudah pernah digunakan oleh rencana lain.']);
        });
    }

    protected $fillable = ['plan_code', 'customer_name', 'delivery_deadline', 'status', 'revision', 'source_type',
        'source_name', 'total_pcs', 'total_boxes', 'created_by', 'updated_by', 'automatic_stock_source'];

    protected $casts = ['delivery_deadline' => 'date', 'revision' => 'integer',
        'total_pcs' => 'integer', 'total_boxes' => 'integer'];

    public function automaticStockSource(): string
    {
        return $this->automatic_stock_source ?? self::STOCK_SOURCE_DEFAULT;
    }

    public function allowsAutomaticGeneralStock(): bool
    {
        return in_array($this->automaticStockSource(), [self::STOCK_SOURCE_GENERAL, self::STOCK_SOURCE_CUSTOMER_THEN_GENERAL], true);
    }

    public function items()
    {
        return $this->hasMany(ExportDeliveryPlanItem::class)->orderBy('position');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function palletPlan()
    {
        return $this->hasOne(ExportPalletPlan::class);
    }

    public function pendingRevision()
    {
        return $this->hasOne(ExportDeliveryRevision::class, 'delivery_id')->pending();
    }
}
