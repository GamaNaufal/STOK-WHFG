<?php

namespace App\Http\Controllers;

use App\Exports\ReportSnapshot;
use App\Exports\StockViewByBoxIdExport;
use App\Exports\StockViewByPalletExport;
use App\Exports\StockViewByPartExport;
use App\Exports\StreamingWorkbook;
use App\Models\AuditLog;
use App\Models\Box;
use App\Models\MasterLocation;
use App\Models\NotFullBoxRequest;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockInput;
use App\Models\StockWithdrawal;
use App\Models\User;
use App\Services\AuditService;
use App\Services\PalletDeliveryLockService;
use App\Services\StockBoxBatchSelection;
use App\Services\StockBoxDeletionBatch;
use App\Services\StockFreeze;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class StockViewController extends Controller
{
    public function __construct(private readonly PalletDeliveryLockService $palletDeliveryLockService)
    {
    }

    private function resolveDirectBoxTarget(string $search, $items): ?array
    {
        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return null;
        }

        // 1. Exact match on box_number or box_id
        $exactMatches = $items
            ->filter(function ($item) use ($needle) {
                $boxId = isset($item['box_id']) ? (string) $item['box_id'] : '';
                $boxNumber = isset($item['box_number']) ? (string) $item['box_number'] : '';
                if ($boxId === '' && $boxNumber === '') {
                    return false;
                }

                return mb_strtolower($boxId) === $needle
                    || mb_strtolower($boxNumber) === $needle;
            })
            ->values();

        if ($exactMatches->count() === 1) {
            $target = $exactMatches->first();
            if (! empty($target['box_id'])) {
                return [
                    'box_id' => (int) $target['box_id'],
                    'box_number' => (string) ($target['box_number'] ?? ''),
                    'pallet_id' => ! empty($target['pallet_id']) ? (int) $target['pallet_id'] : null,
                    'pallet_number' => (string) ($target['pallet_number'] ?? ''),
                    'status_label' => $target['status_label'] ?? null,
                ];
            }
        }

        // 2. Partial match if exactly 1 box matches
        if ($exactMatches->isEmpty()) {
            $partialMatches = $items
                ->filter(function ($item) use ($needle) {
                    $boxId = isset($item['box_id']) ? (string) $item['box_id'] : '';
                    $boxNumber = isset($item['box_number']) ? (string) $item['box_number'] : '';
                    if ($boxId === '' && $boxNumber === '') {
                        return false;
                    }

                    return ($boxId !== '' && mb_strpos(mb_strtolower($boxId), $needle) !== false)
                        || ($boxNumber !== '' && mb_strpos(mb_strtolower($boxNumber), $needle) !== false);
                })
                ->values();

            if ($partialMatches->count() === 1) {
                $target = $partialMatches->first();
                if (! empty($target['box_id'])) {
                    return [
                        'box_id' => (int) $target['box_id'],
                        'box_number' => (string) ($target['box_number'] ?? ''),
                        'pallet_id' => ! empty($target['pallet_id']) ? (int) $target['pallet_id'] : null,
                        'pallet_number' => (string) ($target['pallet_number'] ?? ''),
                        'status_label' => $target['status_label'] ?? null,
                    ];
                }
            }
        }

        return null;
    }

    private function matchesGlobalSearch(?string $search, ?string $location, ?string $partNumber, ?string $palletNumber, ?string $boxNumber = null, $boxId = null): bool
    {
        if (! filled($search)) {
            return true;
        }

        $needle = mb_strtolower(trim((string) $search));
        if ($needle === '') {
            return true;
        }

        $candidates = [
            (string) ($location ?? ''),
            (string) ($partNumber ?? ''),
            (string) ($palletNumber ?? ''),
            (string) ($boxNumber ?? ''),
            (string) ($boxId ?? ''),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && mb_stripos($candidate, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private function canDeleteStock(?object $user): bool
    {
        return $user && in_array($user->role, ['admin_warehouse', 'supervisi', 'admin'], true);
    }

    private function isBoxLockedByActivePicking(int $boxId, bool $lock = false): bool
    {
        $query = $this->activeBoxPickingQuery()->where('delivery_pick_items.box_id', $boxId);

        return $lock ? $query->lockForUpdate()->first(['delivery_pick_items.id']) !== null : $query->exists();
    }

    private function activeBoxPickingQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('delivery_pick_items')
            ->join('delivery_pick_sessions', 'delivery_pick_sessions.id', '=', 'delivery_pick_items.pick_session_id')
            ->whereIn('delivery_pick_sessions.status', ['pending', 'scanning', 'blocked', 'approved']);
    }

    private function getBoxMutationBlockReason(Box $box, bool $lock = false, ?Collection $qa = null, ?Collection $picking = null): ?string
    {
        if ($qa?->has($box->id) ?? \App\Models\ExpiredBoxHandling::where('source_box_id', $box->id)->exists()) {
            return 'Box memiliki riwayat QA/packing. Gunakan halaman penanganan expired.';
        }
        if ($box->assigned_delivery_order_id !== null) {
            return 'Box sudah di-assign ke delivery dan tidak dapat diubah atau dihapus.';
        }

        if ($picking?->has($box->id) ?? $this->isBoxLockedByActivePicking((int) $box->id, $lock)) {
            return 'Box sedang digunakan dalam sesi picking dan tidak dapat diubah atau dihapus.';
        }

        return null;
    }

    private function syncStockInputHeadersForBox(int $boxId): void
    {
        $stockInputIds = DB::table('stock_input_boxes')
            ->where('box_id', $boxId)
            ->pluck('stock_input_id')
            ->map(fn ($id) => (int) $id)
            ->unique();

        foreach ($stockInputIds as $stockInputId) {
            $mappedBoxes = DB::table('stock_input_boxes as sib')
                ->join('boxes', 'boxes.id', '=', 'sib.box_id')
                ->where('sib.stock_input_id', $stockInputId)
                ->select('boxes.part_number', 'boxes.pcs_quantity', 'boxes.created_at')
                ->get();

            if ($mappedBoxes->isEmpty()) {
                continue;
            }

            DB::table('stock_inputs')
                ->where('id', $stockInputId)
                ->update([
                    'pcs_quantity' => (int) $mappedBoxes->sum('pcs_quantity'),
                    'box_quantity' => $mappedBoxes->count(),
                    'part_numbers' => json_encode(
                        $mappedBoxes->pluck('part_number')->filter()->unique()->values()->all()
                    ),
                    'stored_at' => $mappedBoxes->min('created_at'),
                    'updated_at' => now(),
                ]);
        }
    }

    private function getDefaultSortMode(string $viewMode): string
    {
        return match ($viewMode) {
            'box_id' => 'box_id_asc',
            'pallet' => 'pallet_asc',
            'not_full' => 'created_oldest',
            default => 'part_asc',
        };
    }

    private function getSortOptionsByViewMode(string $viewMode): array
    {
        return match ($viewMode) {
            'box_id' => [
                'box_id_asc' => 'ID stok A-Z',
                'box_id_desc' => 'ID stok Z-A',
                'box_number_asc' => 'ID Box A-Z',
                'box_number_desc' => 'ID Box Z-A',
                'part_asc' => 'Part A-Z',
                'part_desc' => 'Part Z-A',
                'pallet_asc' => 'Pallet A-Z',
                'pallet_desc' => 'Pallet Z-A',
                'pcs_asc' => 'PCS Kecil-Besar',
                'pcs_desc' => 'PCS Besar-Kecil',
                'location_asc' => 'Lokasi A-Z',
                'location_desc' => 'Lokasi Z-A',
                'created_oldest' => 'Paling lama ditambahkan',
                'created_newest' => 'Paling baru ditambahkan',
                'updated_oldest' => 'Paling lama di-update',
                'updated_newest' => 'Terakhir di-update',
            ],
            'pallet' => [
                'pallet_asc' => 'Pallet A-Z',
                'pallet_desc' => 'Pallet Z-A',
                'location_asc' => 'Lokasi A-Z',
                'location_desc' => 'Lokasi Z-A',
                'total_box_asc' => 'Total Box Kecil-Besar',
                'total_box_desc' => 'Total Box Besar-Kecil',
                'total_pcs_asc' => 'Total PCS Kecil-Besar',
                'total_pcs_desc' => 'Total PCS Besar-Kecil',
                'created_oldest' => 'Paling lama ditambahkan',
                'created_newest' => 'Paling baru ditambahkan',
                'updated_oldest' => 'Paling lama di-update',
                'updated_newest' => 'Terakhir di-update',
            ],
            'not_full' => [
                'box_number_asc' => 'ID Box A-Z',
                'box_number_desc' => 'ID Box Z-A',
                'part_asc' => 'Part A-Z',
                'part_desc' => 'Part Z-A',
                'pallet_asc' => 'Pallet A-Z',
                'pallet_desc' => 'Pallet Z-A',
                'pcs_asc' => 'PCS Kecil-Besar',
                'pcs_desc' => 'PCS Besar-Kecil',
                'location_asc' => 'Lokasi A-Z',
                'location_desc' => 'Lokasi Z-A',
                'created_oldest' => 'Paling lama ditambahkan',
                'created_newest' => 'Paling baru ditambahkan',
                'updated_oldest' => 'Paling lama di-update',
                'updated_newest' => 'Terakhir di-update',
            ],
            default => [
                'part_asc' => 'Part A-Z',
                'part_desc' => 'Part Z-A',
                'total_box_asc' => 'Total Box Kecil-Besar',
                'total_box_desc' => 'Total Box Besar-Kecil',
                'total_pcs_asc' => 'Total PCS Kecil-Besar',
                'total_pcs_desc' => 'Total PCS Besar-Kecil',
                'created_oldest' => 'Paling lama ditambahkan',
                'created_newest' => 'Paling baru ditambahkan',
                'updated_oldest' => 'Paling lama di-update',
                'updated_newest' => 'Terakhir di-update',
            ],
        };
    }

    private function normalizeSortMode(string $viewMode, ?string $sortMode): string
    {
        $sortOptions = $this->getSortOptionsByViewMode($viewMode);
        $defaultSortMode = $this->getDefaultSortMode($viewMode);

        if (! $sortMode || ! array_key_exists($sortMode, $sortOptions)) {
            return $defaultSortMode;
        }

        return $sortMode;
    }

    private function toTimestamp($value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        if (is_string($value) && trim($value) !== '') {
            $timestamp = strtotime($value);

            return $timestamp !== false ? $timestamp : null;
        }

        return null;
    }

    private function compareNullableString($left, $right, string $direction = 'asc'): int
    {
        $leftValue = mb_strtolower(trim((string) ($left ?? '')));
        $rightValue = mb_strtolower(trim((string) ($right ?? '')));

        if ($leftValue === '' && $rightValue === '') {
            return 0;
        }

        if ($leftValue === '') {
            return 1;
        }

        if ($rightValue === '') {
            return -1;
        }

        $comparison = strcmp($leftValue, $rightValue);

        return $direction === 'desc' ? -$comparison : $comparison;
    }

    private function compareNullableNumber($left, $right, string $direction = 'asc'): int
    {
        $leftIsMissing = ! is_numeric($left);
        $rightIsMissing = ! is_numeric($right);

        if ($leftIsMissing && $rightIsMissing) {
            return 0;
        }

        if ($leftIsMissing) {
            return 1;
        }

        if ($rightIsMissing) {
            return -1;
        }

        $comparison = ((float) $left) <=> ((float) $right);

        return $direction === 'desc' ? -$comparison : $comparison;
    }

    private function compareNullableTimestamp($left, $right, string $direction = 'asc'): int
    {
        $leftTimestamp = $this->toTimestamp($left);
        $rightTimestamp = $this->toTimestamp($right);

        if ($leftTimestamp === null && $rightTimestamp === null) {
            return 0;
        }

        if ($leftTimestamp === null) {
            return 1;
        }

        if ($rightTimestamp === null) {
            return -1;
        }

        $comparison = $leftTimestamp <=> $rightTimestamp;

        return $direction === 'desc' ? -$comparison : $comparison;
    }

    private function buildPartGroups($items)
    {
        return collect($items)
            ->groupBy('part_number')
            ->map(fn ($itemGroup) => ['part_number' => $itemGroup->first()['part_number'], 'items' => $itemGroup]
                + $this->summarizeStockGroup($itemGroup));
    }

    private function buildPalletGroups($items, array $mergedPalletIds = [])
    {
        $mergedPallets = array_fill_keys($mergedPalletIds, true);

        return collect($items)
            ->groupBy('pallet_id')
            ->map(function ($itemGroup) use ($mergedPallets) {
                $firstItem = $itemGroup->first();
                return [
                    'pallet_id' => $firstItem['pallet_id'],
                    'pallet_number' => $firstItem['pallet_number'],
                    'location' => $firstItem['location'] ?? 'Unknown',
                    'items' => $itemGroup,
                    'is_merged' => isset($mergedPallets[$firstItem['pallet_id']]),
                ] + $this->summarizeStockGroup($itemGroup);
            });
    }

    private function summarizeStockGroup($items): array
    {
        $box = $pcs = $expiredBox = $expiredPcs = 0;
        $first = $latest = null;
        $firstTimestamp = $latestTimestamp = null;
        foreach ($items as $item) {
            $box += $item['box_quantity'];
            $pcs += $item['pcs_quantity'];
            if ($item['is_expired'] ?? false) {
                $expiredBox += $item['box_quantity'];
                $expiredPcs += $item['pcs_quantity'];
            }
            $created = $this->toTimestamp($item['created_at'] ?? null);
            if ($first === null || $created < $firstTimestamp) {
                $first = $item;
                $firstTimestamp = $created;
            }
            $updated = $this->toTimestamp($item['updated_at'] ?? null);
            if ($latest === null || $updated > $latestTimestamp) {
                $latest = $item;
                $latestTimestamp = $updated;
            }
        }

        return ['total_box' => (int) $box, 'total_pcs' => $pcs, 'expired_box' => (int) $expiredBox,
            'expired_pcs' => (int) $expiredPcs, 'sort_created_at' => $first['created_at'] ?? null,
            'sort_updated_at' => $latest['updated_at'] ?? ($latest['created_at'] ?? null)];
    }
    private function buildNotFullRows($items)
    {
        return collect($items)
            ->map(function ($item) {
                return [
                    'box_id' => $item['box_id'] ?? null,
                    'pallet_id' => $item['pallet_id'],
                    'box_number' => $item['box_number'] ?? '-',
                    'part_number' => $item['part_number'],
                    'pcs_quantity' => $item['pcs_quantity'],
                    'location' => $item['location'] ?? 'Unknown',
                    'pallet_number' => $item['pallet_number'],
                    'created_at' => $item['created_at'],
                    'updated_at' => $item['updated_at'] ?? $item['created_at'],
                    'reason' => $item['not_full_reason'] ?? null,
                    'is_expired' => (bool) ($item['is_expired'] ?? false),
                ];
            })->values();
    }

    private function sortItemsByBoxId($items, string $sortMode = 'box_id_asc')
    {
        return $this->sortRowsForView('box_id', $items, $sortMode);
    }

    private function sortRowsForView(string $viewMode, $rows, string $sortMode)
    {
        $sortedRows = collect($rows)->sort(function ($left, $right) use ($viewMode, $sortMode) {
            return match ($viewMode) {
                'part' => match ($sortMode) {
                    'part_desc' => $this->compareNullableString($right['part_number'] ?? null, $left['part_number'] ?? null),
                    'total_box_asc' => $this->compareNullableNumber($left['total_box'] ?? null, $right['total_box'] ?? null),
                    'total_box_desc' => $this->compareNullableNumber($right['total_box'] ?? null, $left['total_box'] ?? null),
                    'total_pcs_asc' => $this->compareNullableNumber($left['total_pcs'] ?? null, $right['total_pcs'] ?? null),
                    'total_pcs_desc' => $this->compareNullableNumber($right['total_pcs'] ?? null, $left['total_pcs'] ?? null),
                    'created_oldest' => $this->compareNullableTimestamp($left['sort_created_at'] ?? null, $right['sort_created_at'] ?? null),
                    'created_newest' => $this->compareNullableTimestamp($right['sort_created_at'] ?? null, $left['sort_created_at'] ?? null),
                    'updated_oldest' => $this->compareNullableTimestamp($left['sort_updated_at'] ?? null, $right['sort_updated_at'] ?? null),
                    'updated_newest' => $this->compareNullableTimestamp($right['sort_updated_at'] ?? null, $left['sort_updated_at'] ?? null),
                    default => $this->compareNullableString($left['part_number'] ?? null, $right['part_number'] ?? null),
                },
                'box_id' => match ($sortMode) {
                    'box_id_asc' => $this->compareNullableNumber($left['box_id'] ?? null, $right['box_id'] ?? null),
                    'box_id_desc' => $this->compareNullableNumber($right['box_id'] ?? null, $left['box_id'] ?? null),
                    'box_number_asc' => $this->compareNullableString($left['box_number'] ?? null, $right['box_number'] ?? null),
                    'box_number_desc' => $this->compareNullableString($right['box_number'] ?? null, $left['box_number'] ?? null),
                    'part_asc' => $this->compareNullableString($left['part_number'] ?? null, $right['part_number'] ?? null),
                    'part_desc' => $this->compareNullableString($right['part_number'] ?? null, $left['part_number'] ?? null),
                    'pallet_asc' => $this->compareNullableString($left['pallet_number'] ?? null, $right['pallet_number'] ?? null),
                    'pallet_desc' => $this->compareNullableString($right['pallet_number'] ?? null, $left['pallet_number'] ?? null),
                    'pcs_asc' => $this->compareNullableNumber($left['pcs_quantity'] ?? null, $right['pcs_quantity'] ?? null),
                    'pcs_desc' => $this->compareNullableNumber($right['pcs_quantity'] ?? null, $left['pcs_quantity'] ?? null),
                    'location_asc' => $this->compareNullableString($left['location'] ?? null, $right['location'] ?? null),
                    'location_desc' => $this->compareNullableString($right['location'] ?? null, $left['location'] ?? null),
                    'created_oldest' => $this->compareNullableTimestamp($left['created_at'] ?? null, $right['created_at'] ?? null),
                    'created_newest' => $this->compareNullableTimestamp($right['created_at'] ?? null, $left['created_at'] ?? null),
                    'updated_oldest' => $this->compareNullableTimestamp($left['updated_at'] ?? null, $right['updated_at'] ?? null),
                    'updated_newest' => $this->compareNullableTimestamp($right['updated_at'] ?? null, $left['updated_at'] ?? null),
                    default => $this->compareNullableNumber($left['box_id'] ?? null, $right['box_id'] ?? null),
                },
                'pallet' => match ($sortMode) {
                    'pallet_desc' => $this->compareNullableString($right['pallet_number'] ?? null, $left['pallet_number'] ?? null),
                    'location_asc' => $this->compareNullableString($left['location'] ?? null, $right['location'] ?? null),
                    'location_desc' => $this->compareNullableString($right['location'] ?? null, $left['location'] ?? null),
                    'total_box_asc' => $this->compareNullableNumber($left['total_box'] ?? null, $right['total_box'] ?? null),
                    'total_box_desc' => $this->compareNullableNumber($right['total_box'] ?? null, $left['total_box'] ?? null),
                    'total_pcs_asc' => $this->compareNullableNumber($left['total_pcs'] ?? null, $right['total_pcs'] ?? null),
                    'total_pcs_desc' => $this->compareNullableNumber($right['total_pcs'] ?? null, $left['total_pcs'] ?? null),
                    'created_oldest' => $this->compareNullableTimestamp($left['sort_created_at'] ?? null, $right['sort_created_at'] ?? null),
                    'created_newest' => $this->compareNullableTimestamp($right['sort_created_at'] ?? null, $left['sort_created_at'] ?? null),
                    'updated_oldest' => $this->compareNullableTimestamp($left['sort_updated_at'] ?? null, $right['sort_updated_at'] ?? null),
                    'updated_newest' => $this->compareNullableTimestamp($right['sort_updated_at'] ?? null, $left['sort_updated_at'] ?? null),
                    default => $this->compareNullableString($left['pallet_number'] ?? null, $right['pallet_number'] ?? null),
                },
                'not_full' => match ($sortMode) {
                    'box_number_asc' => $this->compareNullableString($left['box_number'] ?? null, $right['box_number'] ?? null),
                    'box_number_desc' => $this->compareNullableString($right['box_number'] ?? null, $left['box_number'] ?? null),
                    'part_asc' => $this->compareNullableString($left['part_number'] ?? null, $right['part_number'] ?? null),
                    'part_desc' => $this->compareNullableString($right['part_number'] ?? null, $left['part_number'] ?? null),
                    'pallet_asc' => $this->compareNullableString($left['pallet_number'] ?? null, $right['pallet_number'] ?? null),
                    'pallet_desc' => $this->compareNullableString($right['pallet_number'] ?? null, $left['pallet_number'] ?? null),
                    'pcs_asc' => $this->compareNullableNumber($left['pcs_quantity'] ?? null, $right['pcs_quantity'] ?? null),
                    'pcs_desc' => $this->compareNullableNumber($right['pcs_quantity'] ?? null, $left['pcs_quantity'] ?? null),
                    'location_asc' => $this->compareNullableString($left['location'] ?? null, $right['location'] ?? null),
                    'location_desc' => $this->compareNullableString($right['location'] ?? null, $left['location'] ?? null),
                    'created_oldest' => $this->compareNullableTimestamp($left['created_at'] ?? null, $right['created_at'] ?? null),
                    'created_newest' => $this->compareNullableTimestamp($right['created_at'] ?? null, $left['created_at'] ?? null),
                    'updated_oldest' => $this->compareNullableTimestamp($left['updated_at'] ?? null, $right['updated_at'] ?? null),
                    'updated_newest' => $this->compareNullableTimestamp($right['updated_at'] ?? null, $left['updated_at'] ?? null),
                    default => $this->compareNullableString($left['box_number'] ?? null, $right['box_number'] ?? null),
                },
                default => 0,
            };
        })->values();

        return $sortedRows;
    }

    private function getCanonicalPalletByVisibleBoxId(): array
    {
        return DB::table('pallet_boxes as pb')
            ->join('pallets as p', 'p.id', '=', 'pb.pallet_id')
            ->leftJoin('stock_locations as sl', 'sl.pallet_id', '=', 'p.id')
            ->join('boxes as b', 'b.id', '=', 'pb.box_id')
            ->whereNull('p.deleted_at')
            ->whereNull('b.deleted_at')
            ->where('b.is_withdrawn', false)
            ->where(function ($q) {
                $q->whereNull('b.expired_status')->orWhere('b.expired_status', '!=', 'handled');
            })
            ->groupBy('pb.box_id')
            ->select(
                'pb.box_id',
                DB::raw('COALESCE(MIN(CASE WHEN sl.warehouse_location IS NOT NULL AND sl.warehouse_location != "Unknown" THEN pb.pallet_id END), MIN(pb.pallet_id)) as canonical_pallet_id')
            )
            ->pluck('canonical_pallet_id', 'pb.box_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function buildStockItems(?string $search = null)
    {
        $canonicalPalletByBoxId = $this->getCanonicalPalletByVisibleBoxId();

        $palletQuery = Pallet::query()
            ->select(['id', 'pallet_number'])
            ->with([
                'stockLocation:id,pallet_id,warehouse_location',
                'items:id,pallet_id,part_number,box_quantity,pcs_quantity,created_at,updated_at',
                'boxes' => function ($query) {
                    $query->withTrashed()
                        ->select([
                            'boxes.id',
                            'boxes.box_number',
                            'boxes.part_number',
                            'boxes.pcs_quantity',
                            'boxes.is_not_full',
                            'boxes.not_full_reason',
                            'boxes.is_withdrawn',
                            'boxes.expired_status',
                            'boxes.reactivated_until',
                            'boxes.created_at',
                            'boxes.updated_at',
                            'boxes.deleted_at',
                        ]);
                },
            ])
            ->where(function ($q) {
                $q->whereHas('stockLocation', function ($q2) {
                    $q2->where('warehouse_location', '!=', 'Unknown');
                })->orWhereHas('boxes', function ($q2) {
                    $q2->whereNull('boxes.deleted_at')
                        ->where('boxes.is_withdrawn', false)
                        ->where(function ($q3) {
                            $q3->whereNull('boxes.expired_status')->orWhere('boxes.expired_status', '!=', 'handled');
                        });
                });
            });

        $items = [];

        $palletQuery->chunkById(200, function ($pallets) use (&$items, $search, $canonicalPalletByBoxId) {
            foreach ($pallets as $pallet) {
                $location = $pallet->stockLocation->warehouse_location ?? 'Unknown';
                $hasAnyBoxHistory = $pallet->boxes->isNotEmpty();

                // Physical stock includes expired boxes for visibility, but never withdrawn/deleted boxes.
                $visibleBoxes = $pallet->boxes
                    ->whereNull('deleted_at')
                    ->where('is_withdrawn', false)
                    ->reject(fn ($box) => $box->expired_status === 'handled')
                    ->filter(function ($box) use ($canonicalPalletByBoxId, $pallet) {
                        $boxId = (int) $box->id;
                        $canonicalPalletId = (int) ($canonicalPalletByBoxId[$boxId] ?? $pallet->id);

                        return $canonicalPalletId === (int) $pallet->id;
                    });

                if ($visibleBoxes->isNotEmpty()) {
                    if ($search) {
                        $visibleBoxes = $visibleBoxes->filter(function ($box) use ($search, $pallet, $location) {
                            return $this->matchesGlobalSearch(
                                $search,
                                $location,
                                $box->part_number,
                                $pallet->pallet_number,
                                $box->box_number,
                                $box->id
                            );
                        });
                    }

                    foreach ($visibleBoxes as $box) {
                        $items[] = [
                            'box_id' => $box->id,
                            'pallet_id' => $pallet->id,
                            'pallet_number' => $pallet->pallet_number,
                            'location' => $location,
                            'part_number' => $box->part_number,
                            'box_number' => $box->box_number,
                            'box_quantity' => 1,
                            'pcs_quantity' => (int) $box->pcs_quantity,
                            'created_at' => $box->created_at,
                            'updated_at' => $box->updated_at,
                            'is_expired' => $box->isExpiryUnavailable(),
                            'status_label' => $box->isExpiryUnavailable() ? 'Expired' : ($box->expired_status === 'warning' ? 'Warning' : 'Aktif'),
                            'is_not_full' => (bool) $box->is_not_full,
                            'not_full_reason' => $box->not_full_reason,
                        ];
                    }
                } elseif (! $hasAnyBoxHistory) {
                    // Fallback only for legacy pallets that truly have no box history.
                    $legacyItems = $pallet->items->filter(function ($item) {
                        return $item->pcs_quantity > 0 || $item->box_quantity > 0;
                    });

                    if ($search) {
                        $legacyItems = $legacyItems->filter(function ($item) use ($search, $pallet, $location) {
                            return $this->matchesGlobalSearch(
                                $search,
                                $location,
                                $item->part_number,
                                $pallet->pallet_number
                            );
                        });
                    }

                    foreach ($legacyItems as $item) {
                        $items[] = [
                            'box_id' => null,
                            'pallet_id' => $pallet->id,
                            'pallet_number' => $pallet->pallet_number,
                            'location' => $location,
                            'part_number' => $item->part_number,
                            'box_number' => null,
                            'box_quantity' => (int) $item->box_quantity,
                            'pcs_quantity' => (int) $item->pcs_quantity,
                            'created_at' => $item->created_at,
                            'updated_at' => $item->updated_at,
                            'is_not_full' => false,
                            'not_full_reason' => null,
                        ];
                    }
                }
            }
        });

        // Include visible orphan boxes, including expired stock without a current pallet.
        $orphanBoxQuery = Box::query()
            ->whereNull('deleted_at')
            ->where('is_withdrawn', false)
            ->where(function ($q) {
                $q->whereNull('expired_status')->orWhere('expired_status', '!=', 'handled');
            });

        $indexedBoxIds = [];
        if ($search) {
            // Preserve the legacy search fallback for boxes that match SQL's collation
            // but did not match the canonical pallet row in PHP.
            foreach ($items as $item) {
                if ($item['box_id'] !== null) {
                    $indexedBoxIds[$item['box_id']] = true;
                }
            }
            $orphanBoxQuery->where(function ($q) use ($search) {
                $q->where('box_number', 'like', "%{$search}%")
                    ->orWhere('part_number', 'like', "%{$search}%")
                    ->orWhere('id', $search);
            });
        } else {
            // Every visible box linked to a live pallet is already in the canonical list.
            $orphanBoxQuery->whereDoesntHave('pallets');
        }

        foreach ($orphanBoxQuery->lazyById(500) as $box) {
            if (isset($indexedBoxIds[$box->id])) {
                continue;
            }
            $expired = $box->isExpiryUnavailable();
            $items[] = [
                'box_id' => $box->id,
                'pallet_id' => null,
                'pallet_number' => 'Tanpa Pallet',
                'location' => 'Belum Dialokasikan',
                'part_number' => $box->part_number,
                'box_number' => $box->box_number,
                'box_quantity' => 1,
                'pcs_quantity' => (int) $box->pcs_quantity,
                'created_at' => $box->created_at,
                'updated_at' => $box->updated_at,
                'is_expired' => $expired,
                'status_label' => $expired ? 'Expired' : ($box->expired_status === 'warning' ? 'Warning' : 'Aktif'),
                'is_not_full' => (bool) $box->is_not_full,
                'not_full_reason' => $box->not_full_reason ?? 'Orphan Box',
            ];
        }

        return collect($items)->sortBy('created_at');
    }

    public function index(Request $request)
    {
        $search = $request->input('search');
        $viewMode = $request->input('view_mode', 'part'); // Default view by part

        $items = $this->buildStockItems($search);
        $directBoxTarget = filled($search) ? $this->resolveDirectBoxTarget((string) $search, $items) : null;

        // Auto-switch to box_id view mode if user searched a box without specifying view_mode and there are no part matches
        if (! $request->filled('view_mode') && filled($search) && $items->isNotEmpty()) {
            $hasPartMatches = $items->contains(function ($item) use ($search) {
                return mb_stripos((string) ($item['part_number'] ?? ''), trim((string) $search)) !== false;
            });
            if (! $hasPartMatches) {
                $viewMode = 'box_id';
            }
        }

        $sortMode = $this->normalizeSortMode($viewMode, $request->input('sort'));
        $sortOptions = $this->getSortOptionsByViewMode($viewMode);

        if ($viewMode === 'not_full') {
            $items = $items->filter(fn ($item) => ! empty($item['is_not_full']))->values();
        }
        // Calculate total pallets from the filtered items
        $totalPallets = $items->pluck('pallet_id')->unique()->count();

        // Data for "By Part" view
        $groupedByPart = collect();
        if ($viewMode === 'part') {
            $groupedByPart = $this->sortRowsForView('part', $this->buildPartGroups($items), $sortMode);
        }

        $groupedByBoxId = collect();
        if ($viewMode === 'box_id') {
            $groupedByBoxId = $this->sortItemsByBoxId($items, $sortMode);
        }

        // Data for "By Pallet" view
        $groupedByPallet = collect();
        if ($viewMode === 'pallet') {
            $palletIds = $items->pluck('pallet_id')->unique()->values();
            $mergedPalletIds = AuditLog::where('model', 'Pallet')
                ->where('type', 'pallet_merged')
                ->whereIn('model_id', $palletIds)
                ->pluck('model_id')
                ->unique()
                ->toArray();

            $groupedByPallet = $this->sortRowsForView('pallet', $this->buildPalletGroups($items, $mergedPalletIds), $sortMode);
        }

        $notFullBoxes = collect();
        if ($viewMode === 'not_full') {
            $notFullBoxes = $this->sortRowsForView('not_full', $this->buildNotFullRows($items), $sortMode);
        }

        // Calculate totals for summary cards regardless of view mode
        // We use the raw items collection to calculate these compatible with both views
        $expiredItems = $items->where('is_expired', true);
        $summaryExpiredBox = $expiredItems->sum('box_quantity');
        $summaryExpiredPcs = $expiredItems->sum('pcs_quantity');
        $summaryTotalBox = $items->sum('box_quantity');
        $summaryTotalPcs = $items->sum('pcs_quantity');
        $summaryTotalParts = $items->pluck('part_number')->unique()->count();
        $allParts = $items->pluck('part_number')->filter()->unique()->values();
        $allPallets = $items->pluck('pallet_number')->filter()->unique()->values();
        $allBoxNumbers = $items->pluck('box_number')->filter()->unique()->values();
        $allLocations = $items->pluck('location')->filter()->unique()->values();
        $masterPartCapacities = PartSetting::query()
            ->orderBy('part_number')->pluck('qty_box', 'part_number');
        // pluck(part_number) returns strings even for all-numeric part labels.
        $masterPartNumbers = $masterPartCapacities->keys()->map(fn ($part) => (string) $part);
        $masterPartCapacities = $masterPartCapacities->all();

        return view('shared.stock-view.index', compact(
            'groupedByPart',
            'groupedByBoxId',
            'groupedByPallet',
            'notFullBoxes',
            'search',
            'viewMode',
            'totalPallets',
            'summaryTotalBox',
            'summaryExpiredBox',
            'summaryExpiredPcs',
            'summaryTotalPcs',
            'summaryTotalParts',
            'allParts',
            'allPallets',
            'allBoxNumbers',
            'allLocations',
            'directBoxTarget',
            'masterPartNumbers',
            'masterPartCapacities',
            'sortMode',
            'sortOptions'
        ));
    }

    // API: Get stock grouped by part number
    public function apiGetStockByPart()
    {
        // This endpoint supplies available stock to withdrawal forms; keep expired stock excluded.
        $items = $this->buildStockItems()->reject(fn ($item) => !empty($item['is_expired']));

        $groupedByPart = $items->groupBy('part_number')->map(function ($itemGroup) {
            $totalPcs = $itemGroup->sum('pcs_quantity');
            $totalBox = $itemGroup->sum('box_quantity');

            return [
                'part_number' => $itemGroup->first()['part_number'],
                'total_box' => (int) $totalBox,
                'total_pcs' => $totalPcs,
            ];
        })->sortBy(function ($row) {
            return mb_strtolower((string) ($row['part_number'] ?? ''));
        }, SORT_STRING)->values();

        return response()->json($groupedByPart);
    }

    // API: Get detailed information for a specific part number
    public function apiGetPartDetail($partNumber)
    {
        $items = $this->buildStockItems()
            ->filter(function ($item) use ($partNumber) {
                return $item['part_number'] === $partNumber;
            })
            ->values();

        if ($items->isEmpty()) {
            return response()->json(['error' => 'Part not found'], 404);
        }

        $totalPcs = $items->sum('pcs_quantity');
        $totalBox = $items->sum('box_quantity');

        $palletDetails = $items->map(function ($item) {
            return [
                'box_id' => $item['box_id'] ?? null,
                'pallet_id' => $item['pallet_id'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'box_number' => $item['box_number'] ?? null,
                'pallet_number' => $item['pallet_number'],
                'box_quantity' => $item['box_quantity'],
                'pcs_quantity' => $item['pcs_quantity'],
                'location' => $item['location'] ?? 'Unknown',
                'created_at' => $item['created_at']->format('d M Y H:i'),
                'stored_at_raw' => optional($item['created_at'])->format('Y-m-d H:i:s'),
                'is_expired' => (bool) ($item['is_expired'] ?? false),
                'status_label' => $item['status_label'] ?? 'Aktif',
                'is_not_full' => (bool) ($item['is_not_full'] ?? false),
                'not_full_reason' => $item['not_full_reason'] ?? null,
            ];
        });

        return response()->json([
            'part_number' => $partNumber,
            'total_box' => (int) $totalBox,
            'total_pcs' => $totalPcs,
            'pallet_count' => $items->pluck('pallet_id')->unique()->count(),
            'pallets' => $palletDetails,
        ]);
    }

    // API: Get detailed information for a specific pallet
    public function apiGetPalletDetail($palletId)
    {
        $pallet = Pallet::with('stockLocation')->find($palletId);

        if (! $pallet) {
            return response()->json(['error' => 'Pallet not found'], 404);
        }

        return response()->json([
            'pallet_id' => $pallet->id,
            'pallet_number' => $pallet->pallet_number,
            'location' => $pallet->stockLocation->warehouse_location ?? 'Unknown',
            'print_url' => route('stock-pallets.print', $pallet),
            'label_url' => $pallet->labelLocationCode() !== null && auth()->user()->canAccessRoute('stock-pallets.label')
                ? route('stock-pallets.label', $pallet) : null,
            'items' => $this->palletDetailItems($pallet),
            'history' => auth()->user()->canAccess('stock_history') ? $this->buildPalletHistory($pallet) : [],
        ]);
    }

    public function printPalletDetail(Request $request, Pallet $pallet)
    {
        $user = $request->user();
        abort_unless($user->canAccess('stock_view') || $pallet->stockInputs()->where('user_id', $user->id)->exists(), 403);

        $fromInput = $request->query('from') === 'input' && $user->canAccess('stock_input_print');
        $items = $this->palletDetailItems($pallet);
        $pages = $items->isEmpty() ? collect([$items]) : $items->chunk(76);

        return response()->view('shared.print.local-pallet-detail', [
            'pallet' => $pallet,
            'location' => $pallet->labelLocationCode() ?? 'Belum tercatat',
            'pages' => $pages,
            'totalBoxes' => $items->sum('box_quantity'),
            'totalPcs' => $items->sum('pcs_quantity'),
            'fromInput' => $fromInput,
            'hasExpired' => ! $fromInput && $items->contains('is_expired', true),
            'printedAt' => now(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function palletDetailItems(Pallet $pallet): Collection
    {
        // Trashed box history prevents fallback to a stale legacy summary.
        $boxes = $pallet->boxes()->withTrashed()->orderByPivot('id')->get();
        if ($boxes->isNotEmpty()) {
            $visibleBoxes = $boxes->whereNull('deleted_at')
                ->where('is_withdrawn', false)
                ->reject(fn ($box) => $box->expired_status === 'handled');
            $originLogs = AuditLog::where('type', 'box_pallet_moved')
                ->where('model', 'Box')
                ->whereIn('model_id', $visibleBoxes->pluck('id'))
                ->orderBy('created_at', 'desc')
                ->get()
                ->groupBy('model_id')
                ->map(function ($logs) {
                    return $logs->first();
                });

            return $visibleBoxes->map(function ($box) use ($originLogs) {
                $origin = $originLogs->get($box->id)?->getOldValuesArray()['from_pallet'] ?? null;
                $isExpired = $box->isExpiryUnavailable();

                return [
                    'box_id' => $box->id,
                    'part_number' => $box->part_number,
                    'box_number' => $box->box_number,
                    'box_quantity' => 1,
                    'pcs_quantity' => (int) $box->pcs_quantity,
                    'created_at' => $box->created_at->format('d M Y H:i'),
                    'stored_at_raw' => $box->created_at->format('Y-m-d H:i:s'),
                    'origin_pallet' => $origin,
                    'is_expired' => $isExpired,
                    'status_label' => $isExpired ? 'Expired' : ($box->expired_status === 'warning' ? 'Warning' : 'Aktif'),
                    'is_not_full' => (bool) $box->is_not_full,
                    'not_full_reason' => $box->not_full_reason,
                ];
            })->values();
        }

        return $pallet->items()->where(fn ($query) => $query->where('pcs_quantity', '>', 0)->orWhere('box_quantity', '>', 0))
            ->orderBy('id')->get()->map(function ($item) {
                return [
                    'box_id' => null,
                    'part_number' => $item->part_number,
                    'box_number' => '-',
                    'box_quantity' => (int) $item->box_quantity,
                    'pcs_quantity' => (int) $item->pcs_quantity,
                    'created_at' => $item->created_at->format('d M Y H:i'),
                    'stored_at_raw' => $item->created_at->format('Y-m-d H:i:s'),
                    'origin_pallet' => null,
                    'is_not_full' => false,
                    'not_full_reason' => null,
                ];
            })->values();
    }

    public function palletHistory($palletId)
    {
        $user = Auth::user();
        if (! $user || ! in_array($user->role, ['warehouse_operator', 'ppc', 'admin_warehouse', 'supervisi', 'admin'], true)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $pallet = Pallet::with('stockLocation')->findOrFail($palletId);

        return response()->json([
            'pallet_id' => $pallet->id,
            'pallet_number' => $pallet->pallet_number,
            'location' => $pallet->stockLocation->warehouse_location ?? 'Unknown',
            'history' => $this->buildPalletHistory($pallet),
        ]);
    }

    private function buildPalletHistory(Pallet $pallet): array
    {
        // 1. Pallet audit logs
        $palletLogs = AuditLog::query()
            ->with('user')
            ->where(function ($q) use ($pallet) {
                $q->where(function ($q2) use ($pallet) {
                    $q2->where('model', 'Pallet')
                        ->where('model_id', $pallet->id);
                })->orWhere(function ($q2) use ($pallet) {
                    $q2->where('type', 'pallet_merged')
                        ->where('description', 'like', "%{$pallet->pallet_number}%");
                });
            })
            ->get()
            ->map(function ($log) {
                return [
                    'id' => 'audit_'.$log->id,
                    'action' => $log->action,
                    'type' => $log->type,
                    'description' => $log->description,
                    'user_name' => $log->user?->name ?? 'System',
                    'created_at_raw' => $log->created_at,
                    'created_at' => optional($log->created_at)->format('d M Y H:i:s'),
                ];
            });

        // 2. Stock inputs associated with this pallet
        $stockInputs = StockInput::where('pallet_id', $pallet->id)
            ->with('user')
            ->get()
            ->map(function ($si) {
                $time = $si->stored_at ?? $si->created_at;
                $carbonTime = $time ? \Carbon\Carbon::parse($time) : null;
                $locText = $si->warehouse_location ? " di lokasi {$si->warehouse_location}" : '';

                return [
                    'id' => 'si_'.$si->id,
                    'action' => 'stock_input',
                    'type' => 'stock_input',
                    'description' => "Input stok {$si->pcs_quantity} PCS ({$si->box_quantity} box){$locText}",
                    'user_name' => $si->user?->name ?? 'System',
                    'created_at_raw' => $carbonTime,
                    'created_at' => $carbonTime ? $carbonTime->format('d M Y H:i:s') : '-',
                ];
            });

        // 3. Box movements in/out of this pallet
        $boxMoves = AuditLog::query()
            ->where('type', 'box_pallet_moved')
            ->where(function ($q) use ($pallet) {
                $q->where('old_values', 'like', '%"from_pallet":"'.$pallet->pallet_number.'"%')
                    ->orWhere('new_values', 'like', '%"to_pallet":"'.$pallet->pallet_number.'"%');
            })
            ->with('user')
            ->get()
            ->map(function ($log) {
                return [
                    'id' => 'move_'.$log->id,
                    'action' => 'box_pallet_moved',
                    'type' => $log->type,
                    'description' => $log->description,
                    'user_name' => $log->user?->name ?? 'System',
                    'created_at_raw' => $log->created_at,
                    'created_at' => optional($log->created_at)->format('d M Y H:i:s'),
                ];
            });

        return $palletLogs
            ->concat($stockInputs)
            ->concat($boxMoves)
            ->sortByDesc(function ($item) {
                return $item['created_at_raw'] ? \Carbon\Carbon::parse($item['created_at_raw'])->timestamp : 0;
            })
            ->take(50)
            ->map(function ($item) {
                unset($item['created_at_raw']);

                return $item;
            })
            ->values()
            ->all();
    }

    public function updateBox(Request $request, $boxId)
    {
        $user = Auth::user();
        if (! $user || ! in_array($user->role, ['admin_warehouse', 'admin'], true)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'part_number' => [
                'required',
                'string',
                'max:100',
                function ($attribute, $value, $fail) {
                    if (! $this->findExactPartSetting($value)) {
                        $fail('No Part tidak ditemukan di Master Part.');
                    }
                },
            ],
            'pcs_quantity' => 'required|integer|min:1',
            'stored_at' => 'required|date',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $newPartNumber = trim((string) $validated['part_number']);
        $newPcsQuantity = (int) $validated['pcs_quantity'];
        $newStoredAt = Carbon::parse($validated['stored_at']);

        $box = Box::withTrashed()->with('pallets')->whereKey($boxId)->first();

        if (! $box || $box->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Box tidak ditemukan atau sudah dihapus.',
            ], 404);
        }

        if ($box->is_withdrawn || $box->isExpiryUnavailable()) {
            return response()->json([
                'success' => false,
                'message' => 'Box tidak bisa diedit karena statusnya tidak aktif.',
            ], 422);
        }

        $oldPartNumber = (string) $box->part_number;
        $oldPcsQuantity = (int) $box->pcs_quantity;
        $isSamePart = $oldPartNumber === $newPartNumber;
        $isSamePcs = $oldPcsQuantity === $newPcsQuantity;
        $isSameStoredAtMinute = optional($box->created_at)->format('Y-m-d H:i') === $newStoredAt->format('Y-m-d H:i');

        if ($isSamePart && $isSamePcs && $isSameStoredAtMinute) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada perubahan data box. Aksi tidak diproses.',
            ], 422);
        }

        DB::beginTransaction();

        try {
            StockFreeze::assertWritable('domestic');
            $box = Box::withTrashed()->whereKey($boxId)->lockForUpdate()->first();

            if (! $box || $box->trashed()) {
                throw new \RuntimeException('Box tidak ditemukan atau sudah dihapus.');
            }

            $partSetting = PartSetting::where('part_number', $newPartNumber)
                ->lockForUpdate()
                ->first();
            $fixedQty = (int) ($partSetting?->qty_box ?? 0);

            if (! $partSetting || $fixedQty <= 0) {
                throw new \RuntimeException('Fixed qty Master Part tidak valid.');
            }

            if ($newPcsQuantity > $fixedQty) {
                throw new \RuntimeException('Qty PCS tidak boleh melebihi fixed qty Master Part.');
            }

            $isNotFull = $newPcsQuantity < $fixedQty;

            if ($box->is_withdrawn || $box->isExpiryUnavailable()) {
                throw new \RuntimeException('Box tidak bisa diedit karena statusnya tidak aktif.');
            }

            if ($blockReason = $this->getBoxMutationBlockReason($box)) {
                throw new \RuntimeException($blockReason);
            }

            $pallets = $box->pallets()->lockForUpdate()->get();
            $blockingBox = $this->palletDeliveryLockService->blockingBoxForPallets($pallets->pluck('id')->all(), true);
            if ($blockingBox) {
                throw new \RuntimeException('Pallet tidak dapat diubah karena box '.$blockingBox->box_number.' sedang dalam proses delivery aktif.');
            }

            foreach ($pallets as $pallet) {
                $oldItem = PalletItem::where('pallet_id', $pallet->id)
                    ->where('part_number', $oldPartNumber)
                    ->lockForUpdate()
                    ->first();

                if ($oldPartNumber === $newPartNumber) {
                    if ($oldItem) {
                        $oldItem->pcs_quantity = max(0, (int) $oldItem->pcs_quantity - $oldPcsQuantity + $newPcsQuantity);
                        $oldItem->save();
                    }
                } else {
                    if ($oldItem) {
                        $oldItem->box_quantity = max(0, (int) $oldItem->box_quantity - 1);
                        $oldItem->pcs_quantity = max(0, (int) $oldItem->pcs_quantity - $oldPcsQuantity);
                        $oldItem->save();
                    }

                    $newItem = PalletItem::firstOrCreate(
                        [
                            'pallet_id' => $pallet->id,
                            'part_number' => $newPartNumber,
                        ],
                        [
                            'box_quantity' => 0,
                            'pcs_quantity' => 0,
                        ]
                    );

                    $newItem = PalletItem::whereKey($newItem->id)->lockForUpdate()->firstOrFail();

                    $newItem->box_quantity = (int) $newItem->box_quantity + 1;
                    $newItem->pcs_quantity = (int) $newItem->pcs_quantity + $newPcsQuantity;
                    $newItem->save();
                }
            }

            $oldValues = [
                'box_number' => $box->box_number, 'identity_cycle' => $box->identity_cycle,
                'part_number' => $box->part_number,
                'pcs_quantity' => (int) $box->pcs_quantity,
                'stored_at' => optional($box->created_at)->format('Y-m-d H:i:s'),
            ];

            $box->part_number = $newPartNumber;
            $box->pcs_quantity = $newPcsQuantity;
            $box->qty_box = $fixedQty;
            $box->is_not_full = $isNotFull;
            if (! $isNotFull) {
                $box->not_full_reason = null;
            } else {
                $box->not_full_reason = $box->not_full_reason ?? 'Diperbarui via Edit Box';
            }
            $box->qr_code = $box->box_number.'|'.$newPartNumber.'|'.$newPcsQuantity;
            $box->created_at = $newStoredAt;
            $box->save();

            $this->syncStockInputHeadersForBox((int) $box->id);

            $newValues = [
                'box_number' => $box->box_number, 'identity_cycle' => $box->identity_cycle,
                'part_number' => $box->part_number,
                'pcs_quantity' => (int) $box->pcs_quantity,
                'stored_at' => optional($box->created_at)->format('Y-m-d H:i:s'),
                'reason' => $validated['reason'],
            ];

            AuditService::log(
                'other',
                'box_updated_by_admin_warehouse',
                'Box',
                $box->id,
                $oldValues,
                $newValues,
                $validated['reason']
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui box: '.$e->getMessage(),
            ], $e instanceof \RuntimeException || $e instanceof \Illuminate\Validation\ValidationException ? 422 : 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail box berhasil diperbarui.',
            'box' => [
                'id' => $box->id,
                'box_number' => $box->box_number,
                'part_number' => $box->part_number,
                'pcs_quantity' => (int) $box->pcs_quantity,
                'stored_at' => optional($box->created_at)->format('d M Y H:i'),
            ],
        ]);
    }

    public function boxHistory($boxId)
    {
        $user = Auth::user();
        if (! $user || ! in_array($user->role, ['warehouse_operator', 'ppc', 'admin_warehouse', 'supervisi', 'admin'], true)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $box = Box::withTrashed()->findOrFail($boxId);

        // 1. Audit logs for Box
        $boxLogs = AuditLog::query()
            ->with('user')
            ->where('model', 'Box')
            ->where('model_id', $box->id)
            ->get()
            ->map(fn ($log) => [
                'id' => 'audit_'.$log->id,
                'action' => $log->action,
                'type' => $log->type,
                'description' => $log->description,
                'old_values' => $log->getOldValuesArray(),
                'new_values' => $log->getNewValuesArray(),
                'user_name' => $log->user?->name ?? 'System',
                'created_at_raw' => $log->created_at,
                'created_at' => optional($log->created_at)->format('d M Y H:i:s'),
            ]);

        // 2. Stock Input events via stock_input_boxes
        $boxStockInputs = DB::table('stock_input_boxes as sib')
            ->join('stock_inputs as si', 'si.id', '=', 'sib.stock_input_id')
            ->leftJoin('pallets as p', 'p.id', '=', 'si.pallet_id')
            ->leftJoin('users as u', 'u.id', '=', 'si.user_id')
            ->where('sib.box_id', $box->id)
            ->select('si.*', 'p.pallet_number', 'u.name as user_name')
            ->get()
            ->map(function ($si) {
                $time = $si->stored_at ?? $si->created_at;
                $carbonTime = $time ? \Carbon\Carbon::parse($time) : null;
                $palletText = $si->pallet_number ? "Pallet {$si->pallet_number}" : 'Pallet';
                $locationText = $si->warehouse_location ? " di lokasi {$si->warehouse_location}" : '';

                return [
                    'id' => 'si_'.$si->id,
                    'action' => 'stock_input',
                    'type' => 'stock_input',
                    'description' => "Input stok box ke {$palletText}{$locationText}",
                    'old_values' => [],
                    'new_values' => [
                        'pallet_number' => $si->pallet_number,
                        'warehouse_location' => $si->warehouse_location,
                        'pcs_quantity' => $si->pcs_quantity,
                    ],
                    'user_name' => $si->user_name ?? 'System',
                    'created_at_raw' => $carbonTime,
                    'created_at' => $carbonTime ? $carbonTime->format('d M Y H:i:s') : '-',
                ];
            });

        // 3. Stock Withdrawals
        $boxWithdrawals = StockWithdrawal::query()
            ->with('user')
            ->where('box_id', $box->id)
            ->get()
            ->map(function ($sw) {
                $carbonTime = $sw->withdrawn_at ?? $sw->created_at;
                $notes = $sw->notes ? " (Catatan: {$sw->notes})" : '';

                return [
                    'id' => 'sw_'.$sw->id,
                    'action' => 'stock_withdrawn',
                    'type' => 'stock_withdrawn',
                    'description' => "Pengambilan/Withdrawal stok {$sw->pcs_quantity} PCS dari lokasi {$sw->warehouse_location}{$notes}",
                    'old_values' => [],
                    'new_values' => [
                        'status' => $sw->status,
                        'warehouse_location' => $sw->warehouse_location,
                        'pcs_quantity' => $sw->pcs_quantity,
                    ],
                    'user_name' => $sw->user?->name ?? 'System',
                    'created_at_raw' => $carbonTime,
                    'created_at' => $carbonTime ? $carbonTime->format('d M Y H:i:s') : '-',
                ];
            });

        $allHistory = $boxLogs
            ->concat($boxStockInputs)
            ->concat($boxWithdrawals)
            ->sortByDesc(function ($item) {
                return $item['created_at_raw'] ? \Carbon\Carbon::parse($item['created_at_raw'])->timestamp : 0;
            })
            ->take(50)
            ->map(function ($item) {
                unset($item['created_at_raw']);

                return $item;
            })
            ->values();

        return response()->json([
            'box_id' => $box->id,
            'box_number' => $box->box_number,
            'identity_cycle' => (int) $box->identity_cycle,
            'uses' => Box::withTrashed()->where('box_number', $box->box_number)->orderByDesc('identity_cycle')
                ->get(['id', 'identity_cycle', 'part_number', 'pcs_quantity', 'created_at', 'deleted_at'])->map(fn ($use) => [
                    'id' => $use->id, 'cycle' => (int) $use->identity_cycle, 'part_number' => $use->part_number,
                    'pcs_quantity' => (int) $use->pcs_quantity, 'received_at' => $use->created_at?->format('d/m/Y H:i'),
                    'archived' => $use->trashed(),
                ]),
            'history' => $allHistory,
        ]);
    }

    public function deleteBox(Request $request, $boxId)
    {
        $user = Auth::user();
        if (! $this->canDeleteStock($user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $existingBox = Box::withTrashed()->whereKey($boxId)->first();
        if (! $existingBox || $existingBox->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Box tidak ditemukan atau sudah dihapus.',
            ], 404);
        }

        DB::beginTransaction();

        try {
            StockFreeze::assertWritable('domestic');
            $box = Box::withTrashed()->whereKey($boxId)->lockForUpdate()->first();

            if (! $box || $box->trashed()) {
                throw new \RuntimeException('Box tidak ditemukan atau sudah dihapus.');
            }

            if ($blockReason = $this->getBoxMutationBlockReason($box)) {
                throw new \RuntimeException($blockReason);
            }

            $pallets = $box->pallets()->lockForUpdate()->get();
            $blockingBox = $this->palletDeliveryLockService->blockingBoxForPallets($pallets->pluck('id')->all(), true);
            if ($blockingBox) {
                throw new \RuntimeException('Pallet tidak dapat diubah karena box '.$blockingBox->box_number.' sedang dalam proses delivery aktif.');
            }
            $this->removeStockBox($box, $pallets, $user);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus box: '.$e->getMessage(),
            ], $e instanceof \RuntimeException || $e instanceof \Illuminate\Validation\ValidationException ? 422 : 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Box berhasil dihapus dari stok aktif dan stok telah diperbarui.',
        ]);
    }

    public function previewBoxDeletion(Request $request, StockBoxDeletionBatch $batch)
    {
        $actor = $request->user();
        abort_unless($this->canDeleteStock($actor) && $actor->canAccess('stock_delete_box'), 403);

        return response()->json($batch->review($request, Box::INVENTORY_SCOPE,
            $this->inspectBoxDeletion(StockBoxBatchSelection::numbers($request))));
    }

    public function deleteBoxBatch(Request $request, StockBoxDeletionBatch $batch)
    {
        $actor = $request->user();
        abort_unless($this->canDeleteStock($actor) && $actor->canAccess('stock_delete_box'), 403);
        $review = $batch->confirmation($request, Box::INVENTORY_SCOPE);

        StockFreeze::localTransaction(function () use ($batch, $review, $actor) {
            $selection = $this->inspectBoxDeletion($review['numbers'], true);
            $batch->assertCurrent($review, $selection);

            foreach ($selection['boxes']->sortKeys() as $box) {
                $this->removeStockBox($box, $selection['pallets']->get($box->id), $actor, $review,
                    $selection['retire_after'][$box->id] ?? []);
            }
        }, 3);

        return response()->json(['count' => count($review['numbers']), 'reference' => $review['reference']]);
    }

    private function inspectBoxDeletion(array $numbers, bool $lock = false): array
    {
        $boxes = StockBoxBatchSelection::read($numbers, fn ($chunk) => Box::whereIn('box_number', $chunk)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['id', 'box_number', 'part_number', 'pcs_quantity',
                'is_withdrawn', 'expired_status', 'reactivated_until', 'assigned_delivery_order_id', 'created_at', 'updated_at']));
        $byNumber = $boxes->keyBy(fn (Box $box) => 'box:'.$box->box_number);
        $boxIds = $boxes->pluck('id')->all();
        $qa = StockBoxBatchSelection::read($boxIds, fn ($chunk) => \App\Models\ExpiredBoxHandling::whereIn('source_box_id', $chunk)
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('source_box_id'))->flip();
        $picking = StockBoxBatchSelection::read($boxIds, fn ($chunk) => $this->activeBoxPickingQuery()
            ->whereIn('delivery_pick_items.box_id', $chunk)->when($lock, fn ($query) => $query->lockForUpdate())
            ->pluck('delivery_pick_items.box_id'))->flip();
        $links = StockBoxBatchSelection::read($boxIds, fn ($chunk) => DB::table('pallet_boxes')
            ->whereIn('box_id', $chunk)->orderBy('pallet_id')->when($lock, fn ($query) => $query->lockForUpdate())->get());
        $palletsById = StockBoxBatchSelection::read($links->pluck('pallet_id')->unique()->all(), fn ($chunk) => Pallet::whereKey($chunk)
            ->with(['stockLocation', 'currentLocation'])->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get())
            ->keyBy('id');
        $links = $links->groupBy('box_id');
        $blockingPallets = [];
        $palletsByBox = collect();
        $selected = collect();
        $emptyPallets = [];
        $retireAfter = [];
        $rows = [];

        foreach ($numbers as $number) {
            $box = $byNumber->get('box:'.$number);
            if (! $box) {
                $rows[] = ['number' => $number, 'reason' => 'Box tidak ditemukan atau sudah dihapus.'];
                continue;
            }

            $pallets = $links->get($box->id, collect())->map(fn ($link) => $palletsById->get($link->pallet_id))->filter()->values();
            $palletsByBox->put($box->id, $pallets);
            $reason = $box->is_withdrawn || $box->expired_status === 'handled'
                ? 'Box sudah keluar dari penyimpanan.' : $this->getBoxMutationBlockReason($box, $lock, $qa, $picking);
            $palletIds = $pallets->pluck('id')->all();
            $key = implode(',', $palletIds);
            if (! array_key_exists($key, $blockingPallets)) {
                $blockingPallets[$key] = $this->palletDeliveryLockService->blockingBoxForPallets($palletIds, $lock);
            }
            if ($blockingBox = $blockingPallets[$key]) {
                $reason ??= 'Pallet terkunci oleh proses delivery box '.$blockingBox->box_number.'.';
            }
            if ($reason === null) {
                $selected->put($box->id, $box);
            }

            $rows[] = [
                'id' => $box->id,
                'number' => $number,
                'part' => $box->part_number,
                'pcs' => (int) $box->pcs_quantity,
                'pallets' => $pallets->map(fn (Pallet $pallet) => [
                    'id' => $pallet->id,
                    'label' => $pallet->pallet_number,
                    'location' => $pallet->currentLocation?->code ?? $pallet->stockLocation?->warehouse_location,
                ])->all(),
                'version' => [$box->getRawOriginal('updated_at'), $box->expired_status, $box->isExpiryUnavailable()],
                'reason' => $reason,
            ];
        }

        $selectedPallets = $palletsByBox->only($selected->keys()->all());
        $firstSelected = [];
        foreach ($selectedPallets->sortKeys() as $id => $pallets) {
            foreach ($pallets as $pallet) {
                $firstSelected[$pallet->id] ??= $id;
            }
        }
        $affectedPallets = $selectedPallets->flatten(1)->unique('id')->sortBy('id');
        foreach ($affectedPallets as $pallet) {
            $remaining = $pallet->storedBoxes()->when($lock, fn ($query) => $query->lockForUpdate())->pluck('boxes.id');
            if (! $remaining->contains(fn ($id) => ! $selected->has($id))) {
                $retireAfter[$remaining->max() ?? $firstSelected[$pallet->id]][] = $pallet->id;
                $emptyPallets[] = [
                    'id' => $pallet->id,
                    'location' => $pallet->currentLocation?->code ?? $pallet->stockLocation?->warehouse_location,
                ];
            }
        }

        return ['rows' => $rows, 'empty_pallets' => $emptyPallets, 'boxes' => $selected,
            'pallets' => $palletsByBox, 'retire_after' => $retireAfter];
    }

    private function removeStockBox(Box $box, Collection $pallets, User $user, ?array $batch = null, ?array $retirePallets = null): void
    {
        $affectedPalletIds = $pallets->pluck('id')->map(fn ($id) => (int) $id)->values();

        $oldValues = [
            'box_id' => $box->id,
            'box_number' => $box->box_number,
            'part_number' => $box->part_number,
            'pcs_quantity' => (int) $box->pcs_quantity,
            'stored_at' => optional($box->created_at)->format('Y-m-d H:i:s'),
            'pallets' => $pallets->map(fn ($p) => [
                'id' => $p->id,
                'pallet_number' => $p->pallet_number,
            ])->values()->all(),
        ];

        foreach ($pallets as $pallet) {
            $item = PalletItem::where('pallet_id', $pallet->id)
                ->where('part_number', $box->part_number)
                ->lockForUpdate()
                ->first();

            if ($item) {
                $item->box_quantity = max(0, (int) $item->box_quantity - 1);
                $item->pcs_quantity = max(0, (int) $item->pcs_quantity - (int) $box->pcs_quantity);

                if ((int) $item->box_quantity === 0 && (int) $item->pcs_quantity === 0) {
                    $item->delete();
                } else {
                    $item->save();
                }
            }
        }

        // Keep historical stock input mappings intact by using soft delete.
        $box->delete();

        $autoDeletedPallets = collect();
        $batchAudit = $batch ? ['batch_reference' => $batch['reference'], 'reason' => $batch['reason']] : [];

        foreach ($retirePallets ?? $affectedPalletIds as $palletId) {
            $pallet = Pallet::whereKey($palletId)->lockForUpdate()->first();
            if (! $pallet) {
                continue;
            }

            $remainingStoredBoxes = $pallet->storedBoxes()
                ->lockForUpdate()
                ->count();

            if ($remainingStoredBoxes === 0) {
                $palletNumber = (string) $pallet->pallet_number;

                \App\Models\MasterLocation::where('current_pallet_id', $palletId)
                    ->update([
                        'is_occupied' => false,
                        'current_pallet_id' => null,
                        'updated_at' => now(),
                    ]);

                $pallet->stockLocation()->delete();
                $pallet->delete();
                $autoDeletedPallets->push([
                    'id' => $palletId,
                    'pallet_number' => $palletNumber,
                ]);

                AuditService::record(
                    'other',
                    'pallet_deleted_by_stock_view',
                    'Pallet',
                    $palletId,
                    $user->id,
                    [
                        'pallet_id' => $palletId,
                        'pallet_number' => $palletNumber,
                        'reason' => 'auto_deleted_after_last_box_removed',
                    ],
                    [
                        'deleted' => true,
                        'deleted_by_role' => $user->role,
                        'trigger' => 'delete_box',
                    ] + $batchAudit,
                    sprintf('Pallet %s terhapus otomatis karena box terakhir dihapus', $palletNumber)
                );

                continue;
            }

            // Removed wipe-and-rebuild logic to preserve legacy stock.
            // PalletItem updates are handled incrementally above.
        }

        AuditService::record(
            'other',
            'box_deleted_by_stock_view',
            'Box',
            (int) $box->id,
            $user->id,
            $oldValues,
            [
                'deleted' => true,
                'deleted_by_role' => $user->role,
                'auto_deleted_pallets' => $autoDeletedPallets->all(),
            ] + $batchAudit,
            sprintf('Box %s dihapus dari stok aktif (soft delete) melalui stock view', $oldValues['box_number'] ?? (string) $box->id)
        );
    }

    public function deletePallet(Request $request, $palletId)
    {
        $user = Auth::user();
        if (! $this->canDeleteStock($user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();

        try {
            StockFreeze::assertWritable('domestic');
            $pallet = Pallet::with(['stockLocation', 'items'])->whereKey($palletId)->lockForUpdate()->firstOrFail();
            $attachedBoxes = $pallet->boxes()->lockForUpdate()->get();

            $blockingBox = $this->palletDeliveryLockService->blockingBoxForPallets([(int) $pallet->id], true);
            if ($blockingBox) {
                throw new \RuntimeException('Pallet tidak dapat dihapus karena box '.$blockingBox->box_number.' sedang dalam proses delivery aktif.');
            }

            $protectedBox = $attachedBoxes->first(
                fn ($box) => $this->getBoxMutationBlockReason($box) !== null
            );
            if ($protectedBox) {
                throw new \RuntimeException(
                    "Box {$protectedBox->box_number} masih di-assign atau digunakan dalam sesi picking. Pallet tidak dapat dihapus."
                );
            }

            $oldValues = [
                'pallet_id' => $pallet->id,
                'pallet_number' => $pallet->pallet_number,
                'location' => $pallet->stockLocation->warehouse_location ?? 'Unknown',
                'items' => $attachedBoxes->map(fn ($box) => [
                    'box_id' => $box->id,
                    'box_number' => $box->box_number,
                    'part_number' => $box->part_number,
                    'pcs_quantity' => (int) $box->pcs_quantity,
                ])->values()->all(),
            ];

            $softDeletedBoxCount = 0;
            $detachedSharedBoxCount = 0;

            foreach ($attachedBoxes as $box) {
                $box = Box::whereKey($box->id)->lockForUpdate()->first();
                if (! $box) {
                    continue;
                }

                $linkedPalletCount = (int) DB::table('pallet_boxes')
                    ->where('box_id', $box->id)
                    ->lockForUpdate()
                    ->count();

                if ($linkedPalletCount <= 1) {
                    $box->delete();
                    $softDeletedBoxCount++;
                } else {
                    DB::table('pallet_boxes')
                        ->where('pallet_id', $pallet->id)
                        ->where('box_id', $box->id)
                        ->delete();
                    $detachedSharedBoxCount++;
                }
            }

            MasterLocation::where('current_pallet_id', $pallet->id)
                ->update([
                    'is_occupied' => false,
                    'current_pallet_id' => null,
                    'updated_at' => now(),
                ]);

            if ($pallet->stockLocation) {
                $pallet->stockLocation->delete();
            }

            $pallet->delete();

            AuditService::log(
                'other',
                'pallet_deleted_by_stock_view',
                'Pallet',
                (int) $palletId,
                $oldValues,
                [
                    'deleted' => true,
                    'soft_deleted_box_count' => $softDeletedBoxCount,
                    'hard_deleted_box_count' => 0,
                    'detached_shared_box_count' => $detachedSharedBoxCount,
                    'deleted_by_role' => $user->role,
                ],
                sprintf('Pallet %s dihapus dari stok aktif melalui stock view', $oldValues['pallet_number'] ?? (string) $palletId)
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus pallet: '.$e->getMessage(),
            ], $e instanceof \RuntimeException || $e instanceof \Illuminate\Validation\ValidationException ? 422 : 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pallet berhasil dihapus dari stok aktif.',
        ]);
    }

    /**
     * Export stock view by part to Excel
     */
    public function exportByPart(Request $request)
    {
        $search = $request->query('search');
        $sortMode = $this->normalizeSortMode('part', $request->query('sort'));

        return ReportSnapshot::read(function () use ($search, $sortMode) {
            $stocks = $this->buildPartGroups($this->buildStockItems($search));
            $sheet = (new StockViewByPartExport($stocks, $sortMode))->stream();

            return (new StreamingWorkbook)->download([$sheet], 'stock_by_part_'.now()->format('Ymd_His').'.xlsx');
        });
    }

    /**
     * Export stock view by box id to Excel
     */
    public function exportByBoxId(Request $request)
    {
        $search = $request->query('search');
        $sortMode = $this->normalizeSortMode('box_id', $request->query('sort'));
        return ReportSnapshot::read(function () use ($search, $sortMode) {
            $sheet = (new StockViewByBoxIdExport($this->buildStockItems($search), $sortMode))->stream();

            return (new StreamingWorkbook)->download([$sheet], 'stock_by_box_id_'.now()->format('Ymd_His').'.xlsx');
        });
    }

    /**
     * Export stock view by pallet to Excel
     */
    public function exportByPallet(Request $request)
    {
        $search = $request->query('search');
        $sortMode = $this->normalizeSortMode('pallet', $request->query('sort'));

        return ReportSnapshot::read(function () use ($search, $sortMode) {
            // The pallet workbook has no merged marker, so it needs no merge history lookup.
            $stocks = $this->buildPalletGroups($this->buildStockItems($search));
            $sheet = (new StockViewByPalletExport($stocks, $sortMode))->stream();

            return (new StreamingWorkbook)->download([$sheet], 'stock_by_pallet_'.now()->format('Ymd_His').'.xlsx');
        });
    }
}
