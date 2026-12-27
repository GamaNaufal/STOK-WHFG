<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ExportStockPallet;
use App\Models\Pallet;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockBoxMoveBatch
{
    public function __construct(
        private readonly LocalStockBoxMoveService $local,
        private readonly ExportStockBoxMoveService $export,
    ) {}

    public function destinations(string $scope, string $search): array
    {
        return $this->service($scope)->destinations($search);
    }

    public function review(string $scope, array $numbers, int $palletId, User $actor): array
    {
        $selection = $this->service($scope)->inspect($numbers, $palletId);
        $token = $this->canMove($selection) ? Crypt::encryptString(json_encode([
            'actor' => $actor->id, 'scope' => $scope, 'pallet_id' => $palletId,
            'numbers_hash' => StockBoxBatchSelection::fingerprint($numbers),
            'expires' => now()->addMinutes(15)->timestamp, 'reference' => (string) Str::uuid(),
            'fingerprint' => $this->fingerprint($selection), 'destination' => $selection['destination']['label'],
        ], JSON_THROW_ON_ERROR)) : null;

        return [
            'rows' => array_map(fn ($row) => ['number' => $row['number'], 'part' => $row['part'] ?? null,
                'pcs' => $row['pcs'] ?? null, 'source' => $row['source'] ?? null, 'reason' => $row['reason']], $selection['rows']),
            'destination' => $selection['destination'], 'destination_error' => $selection['destination_error'],
            'count' => count($numbers), 'pcs' => array_sum(array_column($selection['rows'], 'pcs')), 'token' => $token,
        ];
    }

    public function confirm(Request $request, string $scope, string $token): array
    {
        $actor = $request->user();
        try {
            $review = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            $review = null;
        }
        if (($review['actor'] ?? null) !== $actor->id || ($review['scope'] ?? null) !== $scope
            || empty($review['fingerprint']) || ($review['expires'] ?? 0) <= now()->timestamp) {
            $this->fail('Tinjauan pemindahan tidak berlaku. Tinjau kembali pilihan box.');
        }
        $numbers = StockBoxBatchSelection::confirmedNumbers($request, $review);

        $work = function () use ($scope, $review, $actor, $numbers) {
            // Serialize replays on the destination even if a later operation has retired that pallet.
            $pallets = $scope === 'export' ? ExportStockPallet::query() : Pallet::withTrashed();
            $pallets->whereKey($review['pallet_id'])->lockForUpdate()->first();
            $recorded = AuditLog::where('type', 'box_pallet_moved')->where('action', 'box_moved_batch')
                ->where('user_id', $actor->id)->where('new_values->activity_reference', $review['reference'])
                ->exists();
            if (! $recorded) {
                $service = $this->service($scope);
                $selection = $service->inspect($numbers, $review['pallet_id'], true);
                if (! $this->canMove($selection) || ! hash_equals($review['fingerprint'], $this->fingerprint($selection))) {
                    $this->fail('Data box, isi, atau lokasi pallet sudah berubah. Tinjau ulang sebelum memindahkan.');
                }
                $service->move($selection['rows'], $selection['destination'], $review['reference'], $actor);
            }

            return ['count' => count($numbers), 'reference' => $review['reference'], 'destination' => $review['destination']];
        };

        return $scope === 'export' ? app(ExportInventoryService::class)->transaction($work) : StockFreeze::localTransaction($work, 3);
    }

    public static function recordMove(string $model, int $id, array $row, array $destination, string $reference, User $actor): void
    {
        AuditService::record('box_pallet_moved', 'box_moved_batch', $model, $id, $actor->id,
            ['from_pallet' => $row['source']['label'], 'from_location' => $row['source']['location'],
                'target_box_count' => $destination['count']],
            ['box_number' => $row['number'], 'part_number' => $row['part'], 'pcs_quantity' => $row['pcs'],
                'target_box_count' => $destination['after_count'], 'source_released' => $row['source_released'],
                'to_pallet' => $destination['label'], 'to_location' => $destination['location'], 'activity_reference' => $reference],
            'Box '.$row['number'].' dipindahkan dari '.$row['source']['label'].' ke '.$destination['label'].'.');
    }

    private function service(string $scope): LocalStockBoxMoveService|ExportStockBoxMoveService
    {
        return $scope === 'export' ? $this->export : $this->local;
    }

    private function canMove(array $selection): bool
    {
        return $selection['destination_error'] === null && ! array_filter(array_column($selection['rows'], 'reason'));
    }

    private function fingerprint(array $selection): string
    {
        return hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['stock' => $message]);
    }
}
