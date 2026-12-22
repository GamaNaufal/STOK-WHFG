<?php

namespace App\Services;

use App\Models\ExportPalletReturn;
use App\Models\ExportPlannedPallet;
use App\Models\ExportStockPallet;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ExportPalletReturnService
{
    public const PENDING = 'Selesaikan seluruh box di antrean pengembalian RD ini sebelum melanjutkan perencanaan.';

    public function pending(int $deliveryId): bool
    {
        return ExportPalletReturn::where('export_delivery_plan_id', $deliveryId)->exists();
    }

    public function assertClear(int $deliveryId): void
    {
        if ($this->pending($deliveryId)) {
            throw ValidationException::withMessages(['returns' => self::PENDING]);
        }
    }

    /** Keep boxes physically at their recorded pallet until the operator confirms the return. */
    public function release(int $deliveryId, ExportPlannedPallet $pallet, Collection $commitments, User $actor): array
    {
        $queued = [];
        $released = [];
        $unused = [];
        foreach ($commitments as $commitment) {
            $box = $commitment->stockBox;
            if (! $box) {
                throw ValidationException::withMessages(['returns' => 'Cocokkan stok fisik box '.$commitment->box_number.' sebelum melepas reservasi.']);
            }
            if ($commitment->placed_at || $commitment->merge_pending_verification
                || $box->currentPallet?->export_planned_pallet_id) {
                if (! $box->currentPallet || $box->state !== 'stored') {
                    throw ValidationException::withMessages(['returns' => 'Lokasi box '.$box->box_number.' belum tercatat. Periksa stok sebelum melanjutkan.']);
                }
                $original = $commitment->picking_source_pallet_id ?: $box->movements()
                    ->where('to_pallet_id', $box->current_pallet_id)->where('from_pallet_id', '<>', $box->current_pallet_id)
                    ->latest('id')->value('from_pallet_id');
                ExportPalletReturn::create(['export_delivery_plan_id' => $deliveryId, 'export_stock_box_id' => $box->id,
                    'pallet_position' => $pallet->position, 'original_pallet_id' => $original]);
                $queued[] = $box->box_number;
            } else {
                $released[] = $box->box_number;
            }
            app(ExportFulfillmentRevisionService::class)->releaseBox($commitment, null, $actor, $unused);
        }

        return ['queued_box_numbers' => $queued, 'released_box_numbers' => $released];
    }

    public function entries(?int $deliveryId = null): Collection
    {
        return ExportPalletReturn::with('delivery')
            ->when($deliveryId, fn ($query) => $query->where('export_delivery_plan_id', $deliveryId))
            ->select(['export_delivery_plan_id', 'pallet_position'])->selectRaw('COUNT(*) AS box_count')
            ->groupBy('export_delivery_plan_id', 'pallet_position')->orderBy('export_delivery_plan_id')->orderBy('pallet_position')->get();
    }

    public function workbench(int $deliveryId, int $position): array
    {
        $rows = ExportPalletReturn::where('export_delivery_plan_id', $deliveryId)->where('pallet_position', $position)
            ->with(['box.currentPallet.plannedPallet', 'originalPallet'])->orderBy('id')->get();
        $pallets = ExportStockPallet::whereNull('retired_at')->whereNull('export_planned_pallet_id')
            ->whereDoesntHave('boxes.pendingReturn')
            ->whereHas('location', fn ($query) => $query->where('is_occupied', true))->withCount('boxes')->orderBy('location_code')->get();
        $locations = app(ExportPalletMoveService::class)->locations()->orderBy('code')->get();
        $groups = $rows->groupBy(fn ($row) => $row->box->part_setting_id.':'.$row->box->pcs_quantity.':'.$row->original_pallet_id);
        $recommendations = app(ExportSparePlacementPolicy::class)->forGroups($groups->map(fn ($group) => [
            'planned' => null, 'actionable' => $group->pluck('box'),
        ]), $pallets->where('boxes_count', '>', 0));

        return compact('groups', 'pallets', 'locations', 'recommendations');
    }

    public function fingerprint(Collection $rows): string
    {
        return hash('sha256', json_encode($rows->sortBy('id')->values()->map(fn ($row) => [
            $row->id, $row->box->revision, $row->box->current_pallet_id,
        ]), JSON_THROW_ON_ERROR));
    }

    public function confirm(int $deliveryId, int $position, array $data, User $actor): void
    {
        abort_unless($actor->canAccess('export_receiving_place'), 403);
        app(ExportInventoryService::class)->transaction(function () use ($deliveryId, $position, $data, $actor) {
            $rows = ExportPalletReturn::where('export_delivery_plan_id', $deliveryId)->where('pallet_position', $position)
                ->whereKey($data['returns'])->with('box')->orderBy('id')->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['returns' => 'Pengembalian ini sudah diproses. Perbarui antrean.']);
            }
            if (! hash_equals($this->fingerprint($rows), $data['fingerprint'])) {
                throw ValidationException::withMessages(['returns' => 'Daftar atau posisi box berubah. Muat ulang pengembalian.']);
            }
            [$type, $target] = explode(':', $data['destination']);
            if ($type === 'pallet') {
                $pallet = ExportStockPallet::whereKey($target)->whereNull('export_planned_pallet_id')
                    ->whereNull('retired_at')->whereDoesntHave('boxes.pendingReturn')->first();
                if (! $pallet) throw ValidationException::withMessages(['destination' => 'Pilih pallet cadangan yang masih aktif.']);
                app(ExportPalletMoveService::class)->assertPickingIdle($pallet);
            }
            if ($type === 'location' && ! app(ExportPalletMoveService::class)->locations()->whereKey($target)->exists()) {
                throw ValidationException::withMessages(['destination' => 'Lokasi tujuan sudah berubah. Pilih lokasi kosong.']);
            }
            app(ExportStockReceivingService::class)->placeReturnedBoxes($rows, [$type.'_id' => (int) $target], $actor);
            AuditService::record('export_pallet_plan', 'boxes_returned', 'ExportDeliveryPlan', $deliveryId, $actor->id,
                [], ['pallet_number' => $position, 'box_numbers' => $rows->pluck('box.box_number')->all(), 'destination' => $data['destination']],
                'Penempatan box pengembalian pallet dikonfirmasi.');
            app(ExportStockAllocationService::class)->allocate($actor, $rows->pluck('box.part_setting_id')->unique()->values()->all());
        });
    }
}
