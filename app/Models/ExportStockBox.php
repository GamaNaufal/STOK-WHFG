<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExportStockBox extends Model
{
    use \App\Models\Concerns\ClaimsGlobalBoxIdentity;
    use \Illuminate\Database\Eloquent\SoftDeletes;

    public const INVENTORY_SCOPE = 'export';

    protected static function booted(): void
    {
        static::created(function (self $box) {
            if ($box->source_box_id && app(\App\Services\ExportCustomerStockPolicy::class)->ready()) {
                $source = self::withTrashed()->findOrFail($box->source_box_id);
                app(\App\Services\ExportCustomerReservationService::class)->inherit($source, $box, User::findOrFail($box->received_by));
            }
        });
    }

    public function customerReservation() { return $this->hasOne(ExportBoxCustomerReservation::class); }

    public function getCustomerOwnerLabelAttribute(): string
    {
        if (! $this->relationLoaded('customerReservation') && ! app(\App\Services\ExportCustomerStockPolicy::class)->ready()) {
            return 'Umum';
        }
        $this->loadMissing('customerReservation.customer');
        return $this->customerReservation?->customer?->name ?? 'Umum';
    }

    public function scopeIdentityHeld($query)
    {
        return $query->whereNull('export_stock_boxes.deleted_at')->whereNotIn('state', ['shipped', 'removed']);
    }

    protected bool $legacyIdentity = false;

    protected function adoptsLegacyIdentity(): bool
    {
        return $this->legacyIdentity;
    }

    public static function registerLegacyIdentity(array $attributes): static
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($attributes) {
            $number = $attributes['box_number'];
            $legacy = \App\Support\BoxIdentity::legacyCommitment($number)->lockForUpdate()->first();
            $registered = \Illuminate\Support\Facades\DB::table('box_identities')->where('box_number', $number)->where('origin_scope', 'export')->exists();
            if (! $legacy || ! $registered || static::identityHeld()->where('box_number', $number)->exists()
                || Box::identityHeld()->where('box_number', $number)->exists()
                || (int) $legacy->part_setting_id !== (int) $attributes['part_setting_id'] || (int) $legacy->pcs_quantity !== (int) $attributes['pcs_quantity']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['issue' => 'Identitas box lama tidak tersedia untuk pencatatan fisik ekspor.']);
            }
            $attributes['first_received_at'] = $legacy->first_received_at;
            $box = new static($attributes);
            $box->legacyIdentity = true;
            $box->save();

            return $box;
        });
    }

    protected $guarded = ['id'];

    protected $casts = ['box_number' => 'string', 'pcs_quantity' => 'integer', 'revision' => 'integer', 'is_not_full' => 'boolean',
        'standard_pcs_quantity' => 'integer', 'receipt_pcs_quantity' => 'integer',
        'first_received_at' => 'datetime', 'stored_at' => 'datetime', 'reactivated_until' => 'datetime'];

    public function expiredHandling()
    {
        return $this->hasOne(ExportExpiredBoxHandling::class, 'source_box_id');
    }

    public function scopeEligible($query)
    {
        return $query->whereDoesntHave('pendingReturn')->whereIn('state', ['received', 'stored'])->where(fn ($q) => $q
            ->where(fn ($r) => $r->whereNotNull('reactivated_until')->where('reactivated_until', '>', now()))
            ->orWhere(fn ($r) => $r->whereNull('reactivated_until')->where('first_received_at', '>', now()->subMonthsNoOverflow(12))));
    }

    public function getExpiryLabelAttribute(): string
    {
        if ($this->expired_status === 'handled') {
            return 'Dalam penanganan QA / packing';
        }
        if ($this->reactivated_until) {
            return $this->reactivated_until->gt(now()) ? 'Aktif · hasil packing' : 'Expired';
        }
        if ($this->first_received_at->lte(now()->subMonthsNoOverflow(12))) {
            return 'Expired';
        }

        return $this->first_received_at->lte(now()->subMonthsNoOverflow(9)) ? 'Warning' : 'Aktif';
    }

    public function assertEligible(): void
    {
        if ($this->pendingReturn()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['box' => 'ID Box '.$this->box_number.' masih menunggu konfirmasi penempatan pengembalian.']);
        }
        if (! in_array($this->state, ['received', 'stored'], true) || $this->expiry_label === 'Expired' || $this->expired_status === 'handled') {
            throw \Illuminate\Validation\ValidationException::withMessages(['box' => 'ID Box '.$this->box_number.' tidak aktif atau expired. Lepaskan reservasi melalui revisi lalu proses QA/packing.']);
        }
    }

    public function part()
    {
        return $this->belongsTo(PartSetting::class, 'part_setting_id')->withTrashed();
    }

    public function currentPallet()
    {
        return $this->belongsTo(ExportStockPallet::class, 'current_pallet_id');
    }

    public function fulfillment()
    {
        return $this->hasOne(ExportFulfillmentBox::class);
    }

    public function pendingReturn()
    {
        return $this->hasOne(ExportPalletReturn::class);
    }

    public function scopeStockCategory($query, string $category)
    {
        $confirmed = fn ($pallet) => $pallet->whereNotNull('ready_at');
        if ($category === 'stored') {
            return $query->whereHas('fulfillment.plannedItem.pallet', $confirmed);
        }

        return $query->whereDoesntHave('fulfillment.plannedItem.pallet', $confirmed);
    }

    public function getStockCategoryLabelAttribute(): string
    {
        $returnPending = $this->relationLoaded('pendingReturn') ? $this->pendingReturn !== null : $this->pendingReturn()->exists();
        if ($returnPending) return 'Menunggu pengembalian';

        return $this->fulfillment?->plannedItem?->pallet?->ready_at ? 'Tersimpan' : 'Stok cadangan';
    }

    public function getStatusLabelAttribute(): string
    {
        return match (true) {
            (bool) $this->fulfillment?->placed_at => 'Terpenuhi',
            (bool) $this->fulfillment?->awaitsQueueAcknowledgment() => 'Direservasi · menunggu Oke FIFO',
            (bool) $this->fulfillment => 'Direservasi · menunggu penempatan',
            $this->state === 'stored' => 'Stok cadangan',
            default => 'Pilih penempatan cadangan',
        };
    }

    public function scopeQueueReady($query)
    {
        return $query->whereDoesntHave('fulfillment', fn ($q) => $q->whereNotNull('allocation_notice_id')
            ->whereDoesntHave('allocationNotice', fn ($n) => $n->whereNotNull('acknowledged_at')));
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function movements()
    {
        return $this->hasMany(ExportStockMovement::class);
    }
}
