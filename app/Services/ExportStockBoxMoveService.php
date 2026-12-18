<?php

namespace App\Services;

use App\Models\ExportStockBox;
use App\Models\ExportStockPallet;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ExportStockBoxMoveService
{
    public function __construct(
        private readonly ExportStockAdminService $stock,
        private readonly ExportStockReceivingService $receiving,
    ) {}

    public function destinations(string $search): array
    {
        $palletNumber = preg_match('/^(?:(?:PLT-EXP|EX)-)?([0-9]{1,15})$/iD', $search, $matches)
            ? (int) $matches[1] : null;

        return ExportStockPallet::whereNull('retired_at')->whereNull('export_planned_pallet_id')
            ->whereHas('location', fn ($location) => $location->where('is_occupied', true)->whereNull('current_pallet_id'))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('location_code', 'like', '%'.$search.'%')->when($palletNumber, fn ($pallet) => $pallet->orWhere('id', $palletNumber))))
            ->withCount('boxes')->orderBy('id')->limit(30)->get()->map($this->summary(...))->all();
    }

    public function inspect(array $numbers, int $targetId, bool $lock = false): array
    {
        $target = ExportStockPallet::with('location')->withCount('boxes')->find($targetId);
        $destination = $target ? $this->summary($target) : null;
        $destinationError = $target ? $this->stock->palletMoveBlockReason($target) : 'Pallet tujuan tidak ditemukan di Stok Ekspor.';
        if ($destinationError === null && $destination['limit'] !== null && $destination['count'] + count($numbers) > $destination['limit']) {
            $destinationError = 'Jumlah box melebihi sisa kapasitas pallet tujuan.';
        }
        $boxes = StockBoxBatchSelection::read($numbers, fn ($chunk) => ExportStockBox::with('currentPallet.location')
            ->whereIn('box_number', $chunk)->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get())
            ->keyBy(fn ($box) => 'box:'.$box->box_number);
        $rows = [];
        foreach ($numbers as $number) {
            $box = $boxes->get('box:'.$number);
            if (! $box) {
                $rows[] = ['number' => $number, 'reason' => 'Box tidak ditemukan di Stok Ekspor.'];
                continue;
            }
            $source = $box->currentPallet;
            $reason = match (true) {
                $box->state !== 'stored' || ! $source => 'Box belum berada pada pallet fisik yang aktif.',
                (int) $source->id === $targetId => 'Box sudah berada di pallet tujuan.',
                default => $this->boxReason($box),
            };
            $rows[] = ['id' => $box->id, 'number' => $number, 'part' => $box->part_number, 'pcs' => (int) $box->pcs_quantity,
                'version' => $box->revision, 'reason' => $reason,
                'source' => $source ? ['id' => $source->id, 'label' => $source->number,
                    'location' => $source->location_code, 'location_id' => $source->master_location_id] : null];
        }

        return ['rows' => $rows, 'destination' => $destination, 'destination_error' => $destinationError];
    }

    public function move(array $rows, array $destination, string $reference, User $actor): void
    {
        $this->receiving->moveStoredBatch($rows, $destination['id'], $reference, $actor);
    }

    private function boxReason(ExportStockBox $box): ?string
    {
        try {
            $box->assertEligible();
        } catch (ValidationException $error) {
            return $error->getMessage();
        }

        return $this->stock->boxBlockReason($box);
    }

    private function summary(ExportStockPallet $pallet): array
    {
        return ['id' => $pallet->id, 'label' => $pallet->number, 'location' => $pallet->location_code,
            'location_id' => $pallet->master_location_id, 'count' => (int) $pallet->boxes_count, 'limit' => $pallet->spareBoxLimit()];
    }
}
