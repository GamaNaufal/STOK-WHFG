<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExportDeliveryRevision extends Model
{
    protected $fillable = ['delivery_id', 'requested_by', 'request_token', 'request_hash', 'status', 'payload', 'proposal'];
    protected $casts = ['payload' => 'array', 'proposal' => 'array'];

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function pallets()
    {
        return $this->belongsToMany(ExportPlannedPallet::class, 'export_delivery_revision_pallets', 'revision_id', 'pallet_id');
    }

    public static function heldPalletIds(): QueryBuilder
    {
        return DB::table('export_delivery_revision_pallets as h')
            ->join('export_delivery_revisions as r', 'r.id', '=', 'h.revision_id')
            ->where('r.status', 'pending')->select('h.pallet_id');
    }

    public static function assertPalletAvailable(?int $id): void
    {
        if ($id && self::heldPalletIds()->where('h.pallet_id', $id)->exists()) {
            throw ValidationException::withMessages(['revision' => 'Pallet menunggu penyesuaian Revisi Rencana Delivery. Buka tinjauan revisi sebelum memproses pallet ini.']);
        }
    }

    public static function assertDeliveryAvailable(int $id): void
    {
        if (self::pending()->where('delivery_id', $id)->exists()) {
            throw ValidationException::withMessages(['revision' => 'Selesaikan atau batalkan revisi yang menunggu penyesuaian pada Rencana Delivery terlebih dahulu.']);
        }
    }
}
