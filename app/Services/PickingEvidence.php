<?php

namespace App\Services;

use App\Models\Box;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Capture the actual locked decision. No audit view should re-plan against today's inventory. */
final class PickingEvidence
{
    public static function capture(string $part, int $required, Collection $pool, array $selected): array
    {
        $ids = array_fill_keys(array_column($selected, 'id'), true);
        $oldestFirst = fn (Box $box) => [$box->created_at?->toDateTimeString(), (int) $box->id];
        $latest = max(array_map($oldestFirst, $selected));
        $remaining = $required;
        $rows = [];
        foreach ($pool as $box) {
            $assigned = $box->assigned_delivery_order_id !== null;
            // Omit the newer free tail. Older free stock still matters when assignments take precedence.
            if (! $assigned && $oldestFirst($box) > $latest) {
                break;
            }
            if ($remaining === 0 && $assigned) {
                continue;
            }
            $chosen = isset($ids[$box->id]);
            $qty = (int) $box->pcs_quantity;
            $reason = match (true) {
                $chosen => 'selected',
                $remaining === 0 => 'assignment',
                $qty > $remaining => 'oversize',
                default => 'combination',
            };
            $rows[] = [
                'box_id' => (int) $box->id, 'box_number' => $box->box_number, 'identity_cycle' => (int) ($box->identity_cycle ?? 1),
                'stored_at' => $box->created_at?->toDateTimeString(), 'pcs_quantity' => $qty,
                'assigned' => $assigned, 'decision' => $reason, 'remaining' => $remaining,
            ];
            if ($chosen) {
                $remaining -= $qty;
            }
        }

        return ['part_number' => $part, 'required' => $required, 'eligible' => $pool->count(), 'compared' => count($rows), 'rows' => $rows];
    }

    public static function withOrigins(array $lines): array
    {
        $ids = collect($lines)->pluck('rows')->collapse()->pluck('box_id');
        $locations = DB::table('pallet_boxes as pb')->join('pallets as p', 'p.id', '=', 'pb.pallet_id')
            ->join('stock_locations as loc', 'loc.pallet_id', '=', 'p.id')
            ->whereIntegerInRaw('pb.box_id', $ids)->whereNull('p.deleted_at')->where('loc.warehouse_location', '!=', 'Unknown')
            ->orderBy('pb.id')->get(['pb.box_id', 'p.pallet_number', 'loc.warehouse_location'])->keyBy('box_id');
        foreach ($lines as $i => $line) {
            foreach ($line['rows'] as $j => $box) {
                $origin = $locations->get($box['box_id']);
                $lines[$i]['rows'][$j] += ['pallet_number' => $origin?->pallet_number, 'warehouse_location' => $origin?->warehouse_location];
            }
        }

        return $lines;
    }
}
