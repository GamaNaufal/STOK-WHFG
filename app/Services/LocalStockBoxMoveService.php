<?php

namespace App\Services;

use App\Models\Box;
use App\Models\ExpiredBoxHandling;
use App\Models\MasterLocation;
use App\Models\NotFullBoxRequest;
use App\Models\Pallet;
use App\Models\StockLocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LocalStockBoxMoveService
{
    public function __construct(private readonly PalletDeliveryLockService $pickingLocks) {}

    public function destinations(string $search): array
    {
        return Pallet::whereHas('currentLocation', fn ($query) => $query->where('is_occupied', true))
            ->whereHas('stockLocation')
            ->with(['currentLocation', 'stockLocation'])->withCount('storedBoxes')
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('pallet_number', 'like', '%'.$search.'%')
                ->orWhereHas('currentLocation', fn ($location) => $location->where('code', 'like', '%'.$search.'%'))))
            ->orderBy('pallet_number')->limit(30)->get()
            ->filter(fn ($pallet) => $this->location($pallet) !== null)
            ->map(fn ($pallet) => $this->summary($pallet, $this->location($pallet)))->values()->all();
    }

    public function inspect(array $numbers, int $targetId, bool $lock = false): array
    {
        $boxes = StockBoxBatchSelection::read($numbers, fn ($chunk) => Box::whereIn('box_number', $chunk)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['id', 'box_number', 'part_number', 'pcs_quantity',
                'is_withdrawn', 'expired_status', 'reactivated_until', 'assigned_delivery_order_id', 'updated_at']));
        $boxIds = $boxes->pluck('id')->all();
        $links = StockBoxBatchSelection::read($boxIds, fn ($chunk) => DB::table('pallet_boxes')->whereIn('box_id', $chunk)
            ->orderBy('pallet_id')->when($lock, fn ($query) => $query->lockForUpdate())->get())->groupBy('box_id');
        $palletIds = $links->flatten(1)->pluck('pallet_id')->push($targetId)->unique()->all();
        $pallets = StockBoxBatchSelection::read($palletIds, fn ($chunk) => Pallet::whereKey($chunk)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get())->keyBy('id');
        $stockLocations = StockBoxBatchSelection::read($palletIds, fn ($chunk) => StockLocation::whereIn('pallet_id', $chunk)
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get())->keyBy('pallet_id');
        $masterLocations = StockBoxBatchSelection::read($palletIds, fn ($chunk) => MasterLocation::whereIn('current_pallet_id', $chunk)
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get())->keyBy('current_pallet_id');
        $blockedPallets = [];
        foreach ($pallets as $pallet) {
            $pallet->setRelation('stockLocation', $stockLocations->get($pallet->id));
            $pallet->setRelation('currentLocation', $masterLocations->get($pallet->id));
            $blockedPallets[$pallet->id] = $this->pickingLocks->blockingBoxForPallets([$pallet->id], $lock);
        }
        $target = $pallets->get($targetId);
        $location = $target ? $this->location($target) : null;
        $destination = $location ? $this->summary($target, $location, $lock) : null;
        $destinationError = match (true) {
            ! $destination => 'Lokasi pallet tujuan belum terkonfirmasi atau pallet sudah tidak tersedia.',
            $destination['legacy_stock'] => 'Pallet tujuan masih berisi stok lama tanpa riwayat ID Box. Pilih pallet lain.',
            (bool) ($blockedPallets[$targetId] ?? null) => 'Pallet tujuan terkunci oleh proses picking.',
            default => null,
        };

        $byNumber = $boxes->keyBy(fn ($box) => 'box:'.$box->box_number);
        $qaIds = StockBoxBatchSelection::read($boxIds, fn ($chunk) => $this->heldIds(
            ExpiredBoxHandling::whereIn('source_box_id', $chunk), 'source_box_id', $lock))->flip();
        $pickingIds = StockBoxBatchSelection::read($boxIds, fn ($chunk) => $this->heldIds(DB::table('delivery_pick_items')
            ->join('delivery_pick_sessions', 'delivery_pick_sessions.id', '=', 'delivery_pick_items.pick_session_id')
            ->whereIn('delivery_pick_items.box_id', $chunk)
            ->whereIn('delivery_pick_sessions.status', ['pending', 'scanning', 'blocked', 'approved']),
            'delivery_pick_items.box_id', $lock))->flip();
        $notFullPallets = StockBoxBatchSelection::read($palletIds, fn ($chunk) => $this->heldIds(
            NotFullBoxRequest::where('status', 'pending')->whereIn('target_pallet_id', $chunk), 'target_pallet_id', $lock))->flip();
        $rows = [];
        foreach ($numbers as $number) {
            $box = $byNumber->get('box:'.$number);
            if (! $box) {
                $rows[] = ['number' => $number, 'reason' => 'Box tidak ditemukan di Stok Lokal.'];
                continue;
            }
            $livePallets = $links->get($box->id, collect())->map(fn ($link) => $pallets->get($link->pallet_id))->filter();
            $source = $livePallets->count() === 1 ? $livePallets->first() : null;
            $sourceLocation = $source ? $this->location($source) : null;
            $reason = match (true) {
                $box->is_withdrawn || $box->isExpiryUnavailable() || $qaIds->has($box->id) => 'Box sudah keluar, expired, atau terkait QA/packing.',
                $box->assigned_delivery_order_id !== null || $pickingIds->has($box->id) => 'Box terikat delivery atau sesi picking.',
                ! $sourceLocation => 'Pallet atau lokasi asal box tidak dapat dipastikan.',
                $source->id === $targetId => 'Box sudah berada di pallet tujuan.',
                (bool) $blockedPallets[$source->id] => 'Pallet asal terkunci oleh proses picking.',
                default => null,
            };
            $rows[] = ['id' => $box->id, 'number' => $number, 'part' => $box->part_number, 'pcs' => (int) $box->pcs_quantity,
                'version' => $box->getRawOriginal('updated_at'), 'reason' => $reason,
                'source' => $sourceLocation ? ['id' => $source->id, 'label' => $source->pallet_number,
                    'location' => $sourceLocation->code, 'location_id' => $sourceLocation->id] : null];
        }
        $bySource = collect($rows)->whereNull('reason')->groupBy('source.id');
        foreach ($bySource as $sourceId => $selected) {
            if (! $notFullPallets->has($sourceId)) {
                continue;
            }
            $selectedIds = $selected->pluck('id')->flip();
            $stored = $pallets->get($sourceId)->storedBoxes()->when($lock, fn ($query) => $query->lockForUpdate())->pluck('boxes.id');
            if (! $stored->contains(fn ($id) => ! $selectedIds->has($id))) {
                foreach ($rows as &$row) {
                    if (($row['source']['id'] ?? null) === $sourceId) {
                        $row['reason'] = 'Pallet asal masih menjadi tujuan permintaan Box Not Full.';
                    }
                }
                unset($row);
            }
        }

        return ['rows' => $rows, 'destination' => $destination, 'destination_error' => $destinationError];
    }

    public function move(array $rows, array $destination, string $reference, User $actor): void
    {
        $target = Pallet::findOrFail($destination['id']);
        $released = [];
        foreach (collect($rows)->groupBy('part') as $part => $boxes) {
            $this->adjustPart($target, (string) $part, $boxes->count(), $boxes->sum('pcs'));
        }
        foreach (collect($rows)->groupBy('source.id') as $sourceId => $boxes) {
            $source = Pallet::findOrFail($sourceId);
            foreach ($boxes->groupBy('part') as $part => $partBoxes) {
                $this->adjustPart($source, (string) $part, -$partBoxes->count(), -$partBoxes->sum('pcs'));
            }
            foreach ($boxes->pluck('id')->chunk(StockBoxBatchSelection::QUERY_CHUNK) as $chunk) {
                $ids = $chunk->all();
                $source->boxes()->detach($ids);
                $target->boxes()->attach($ids);
                Box::whereKey($ids)->touch();
            }

            if (! $source->storedBoxes()->lockForUpdate()->first(['boxes.id'])) {
                $released[$sourceId] = true;
                MasterLocation::where('current_pallet_id', $source->id)->update(['is_occupied' => false, 'current_pallet_id' => null]);
                $source->stockLocation()->delete();
                $source->delete();
            }
        }
        $destination['after_count'] = $destination['count'] + count($rows);
        foreach ($rows as $row) {
            $row['source_released'] = isset($released[$row['source']['id']]);
            StockBoxMoveBatch::recordMove('Box', $row['id'], $row, $destination, $reference, $actor);
        }
    }

    private function heldIds($query, string $column, bool $lock)
    {
        return $query->when($lock, fn ($query) => $query->lockForUpdate())->pluck($column);
    }

    private function location(Pallet $pallet): ?MasterLocation
    {
        $master = $pallet->currentLocation;
        $stock = $pallet->stockLocation;

        return $master && $master->is_occupied && $stock && $stock->warehouse_location === $master->code
            && ($stock->master_location_id === null || (int) $stock->master_location_id === $master->id) ? $master : null;
    }

    private function summary(Pallet $pallet, MasterLocation $location, bool $lock = false): array
    {
        $count = $pallet->stored_boxes_count ?? $pallet->storedBoxes()
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['boxes.id'])->count();
        $legacyStock = false;
        if (! $count && ! $pallet->boxes()->withTrashed()->first(['boxes.id'])) {
            $items = $pallet->items()->when($lock, fn ($query) => $query->lockForUpdate())->get(['box_quantity', 'pcs_quantity']);
            $count = (int) $items->sum('box_quantity');
            $legacyStock = $items->contains(fn ($item) => $item->box_quantity > 0 || $item->pcs_quantity > 0);
        }

        return ['id' => $pallet->id, 'label' => $pallet->pallet_number, 'location' => $location->code,
            'location_id' => $location->id, 'count' => $count, 'limit' => null, 'legacy_stock' => $legacyStock];
    }

    private function adjustPart(Pallet $pallet, string $part, int $boxes, int $pcs): void
    {
        $item = $pallet->items()->where('part_number', $part)->lockForUpdate()->first()
            ?? $pallet->items()->make(['part_number' => $part]);
        $physical = $pallet->activeBoxes()->where('boxes.part_number', $part)->lockForUpdate()->get(['boxes.pcs_quantity']);
        $item->box_quantity = max((int) $item->box_quantity, $physical->count()) + $boxes;
        $item->pcs_quantity = max((int) $item->pcs_quantity, (int) $physical->sum('pcs_quantity')) + $pcs;
        if ($item->box_quantity || $item->pcs_quantity) {
            $item->save();
        } elseif ($item->exists) {
            $item->delete();
        }
    }
}
