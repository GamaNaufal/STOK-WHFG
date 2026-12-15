<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property string $box_number
 * @property string $part_number
 * @property string|null $part_name
 * @property int $pcs_quantity
 * @property int|null $qty_box
 * @property bool $is_withdrawn
 * @property \Illuminate\Support\Carbon|null $withdrawn_at
 * @property bool $is_not_full
 * @property string|null $not_full_reason
 * @property int|null $assigned_delivery_order_id
 * @property string|null $expired_status
 * @property \Illuminate\Support\Carbon|null $handled_at
 * @property int|null $handled_by
 */
class Box extends Model
{
    use SoftDeletes;

    use \App\Models\Concerns\ClaimsGlobalBoxIdentity;

    public const INVENTORY_SCOPE = 'domestic';

    protected static function booted(): void
    {
        static::creating(function (self $box) {
            // The identity insert already wraps this event and the new box in a transaction.
            $part = PartSetting::withTrashed()->where('part_number', $box->part_number)->lockForUpdate()->first();
            if ($part?->trashed()) {
                throw ValidationException::withMessages(['part_number' => 'No Part sudah dihapus dari Master Part. Pilih part yang masih aktif.']);
            }
        });
    }

    public function scopeIdentityHeld($query)
    {
        return $query->whereNull('boxes.deleted_at')->where('boxes.is_withdrawn', false)
            ->whereDoesntHave('expiredHandling', fn ($qa) => $qa->whereIn('status', ['completed', 'rejected']));
    }

    public function scopeForExactPart($query, string $partNumber)
    {
        // Keep the indexed lookup, then exclude variants accepted by legacy collations.
        $query->where('boxes.part_number', $partNumber);
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereRaw('CAST(boxes.part_number AS BINARY) = ?', [$partNumber]);
        }

        return $query;
    }

    protected $fillable = [
        'box_number',
        'part_number',
        'part_name',
        'pcs_quantity',
        'qr_code',
        'user_id',
        'qty_box',
        'type_box',
        'wk_transfer',
        'lot01',
        'lot02',
        'lot03',
        'is_withdrawn',
        'withdrawn_at',
        'is_not_full',
        'not_full_reason',
        'assigned_delivery_order_id',
        'expired_status',
        'handled_at',
        'handled_by',
        'reactivated_until',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_withdrawn' => 'boolean',
        'is_not_full' => 'boolean',
        'withdrawn_at' => 'datetime',
        'handled_at' => 'datetime',
        'reactivated_until' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected $indexes = [
        'part_number',
        'box_number',
        'user_id',
        'created_at',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Relationship ke pallets melalui pallet_boxes table
    public function pallets()
    {
        return $this->belongsToMany(Pallet::class, 'pallet_boxes');
    }

    // Relationship untuk stock withdrawals
    public function stockWithdrawals()
    {
        return $this->hasMany(StockWithdrawal::class);
    }

    // Relationship untuk delivery pick items
    public function deliveryPickItems()
    {
        return $this->hasMany(DeliveryPickItem::class);
    }

    public function stockInputs()
    {
        return $this->belongsToMany(StockInput::class, 'stock_input_boxes');
    }

    public function assignedDeliveryOrder()
    {
        return $this->belongsTo(DeliveryOrder::class, 'assigned_delivery_order_id');
    }

    public function handledBy()
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function expiredHandling()
    {
        return $this->hasOne(ExpiredBoxHandling::class, 'source_box_id');
    }

    // Scope helper
    public static function applyUsableExpiryFilter($query, string $prefix = 'boxes'): void
    {
        $column = $prefix !== '' ? $prefix.'.' : '';
        $query->where(function ($status) use ($column) {
            $status->whereNull($column.'expired_status')
                ->orWhereNotIn($column.'expired_status', ['handled', 'expired']);
        })->where(function ($period) use ($column) {
            $period->whereNull($column.'reactivated_until')
                ->orWhere($column.'reactivated_until', '>', now());
        });
    }

    public function isExpiryUnavailable(): bool
    {
        return in_array($this->expired_status, ['handled', 'expired'], true)
            || ($this->reactivated_until && $this->reactivated_until->lte(now()));
    }

    public function scopeActive($query)
    {
        return $query->where('is_withdrawn', false)
            ->where(function ($q) {
                \App\Models\Box::applyUsableExpiryFilter($q, '');
            });
    }

    public function scopeWithdrawn($query)
    {
        return $query->where('is_withdrawn', true);
    }
}
