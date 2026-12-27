<?php

namespace App\Services;

use App\Models\Box;
use App\Models\DeliveryPickSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DeliveryPickingPlanner
{
    public function plansFor(Collection $orders, ?DeliveryPickSession $activeSession = null, bool $lockRows = false): array
    {
        $orderIds = $orders->pluck('id');
        $parts = $orders->flatMap(fn ($order) => $order->items->pluck('part_number'))->uniqueStrict();
        $stock = $this->candidates($parts, $orderIds, $lockRows)
            ->groupBy(['part_number', fn (Box $box) => $box->assigned_delivery_order_id ?? 0]);
        $activeItems = $activeSession?->items->groupBy('part_number');

        $plans = [];
        foreach ($orders as $order) {
            $lines = [];
            $used = [];
            $boxCount = 0;
            $isActiveOrder = (int) $activeSession?->delivery_order_id === (int) $order->id;

            foreach ($order->items as $item) {
                $part = $item->part_number;
                $required = max(0, (int) $item->quantity - (int) $item->fulfilled_quantity);
                if ($isActiveOrder) {
                    $items = $activeItems->get($part, collect());
                    $qty = (int) $items->sum('pcs_quantity');
                    $boxCount += $items->count();
                    $lines[$item->id] = ['required' => $required, 'qty' => $qty, 'available' => $qty, 'boxes' => []];

                    continue;
                }

                $pool = $stock->get($part, collect());
                $candidates = $pool->get($order->id, collect())->concat($pool->get(0, collect()))
                    ->reject(fn (Box $box) => isset($used[$box->id]));
                [$boxes, $qty] = self::selectBoxes($candidates, $required);
                foreach ($boxes as $box) {
                    $used[$box->id] = true;
                }
                $boxCount += count($boxes);
                $lines[$item->id] = [
                    'required' => $required, 'qty' => $qty, 'available' => (int) $candidates->sum('pcs_quantity'), 'boxes' => $boxes,
                ];
                if ($lockRows && $required > 0 && $qty === $required) {
                    $lines[$item->id]['fifo'] = PickingEvidence::capture($part, $required, $candidates, $boxes);
                }
            }

            $plans[$order->id] = [
                'lines' => $lines,
                'box_count' => $boxCount,
                'ready' => $boxCount > 0 && collect($lines)->every(fn (array $line) => $line['qty'] === $line['required']),
            ];
        }

        return $plans;
    }

    private function candidates(Collection $parts, Collection $orderIds, bool $lockRows): Collection
    {
        if ($parts->isEmpty()) {
            return collect();
        }

        $query = Box::query()->active()
            ->whereIn('boxes.part_number', $parts)
            ->where('boxes.pcs_quantity', '>', 0)
            ->where(fn ($query) => $query->whereNull('boxes.assigned_delivery_order_id')
                ->orWhereIn('boxes.assigned_delivery_order_id', $orderIds))
            ->whereNotIn('boxes.id', DB::table('delivery_pick_items as item')
                ->join('delivery_pick_sessions as session', 'session.id', '=', 'item.pick_session_id')
                ->whereIn('session.status', DeliveryPickSession::ACTIVE_LOCK_STATUSES)
                ->whereNotNull('item.box_id')
                ->select('item.box_id'))
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('pallet_boxes as link')
                ->join('pallets as pallet', 'pallet.id', '=', 'link.pallet_id')
                ->join('stock_locations as location', 'location.pallet_id', '=', 'pallet.id')
                ->whereColumn('link.box_id', 'boxes.id')
                ->whereNull('pallet.deleted_at')
                ->where('location.warehouse_location', '!=', 'Unknown'))
            ->orderBy('boxes.created_at')
            ->orderBy('boxes.id');

        if ($lockRows) {
            $query->lockForUpdate();
        }

        // Fetch each physical box once even if it appears on several pallets.
        $columns = ['boxes.id', 'boxes.part_number', 'boxes.pcs_quantity', 'boxes.assigned_delivery_order_id'];
        if ($lockRows) {
            array_push($columns, 'boxes.created_at', 'boxes.box_number', 'boxes.identity_cycle');
        }

        return $query->get($columns);
    }

    /**
     * The audit review can replay this pure selection against the recorded priority order.
     * @template T of object
     * @param Collection<int, T> $candidates
     * @return array{list<T>, int}
     */
    public static function selectBoxes(Collection $candidates, int $required): array
    {
        if ($required === 0) {
            return [[], 0];
        }

        $selected = [];
        $remaining = $required;
        $eligible = [];
        $countByQuantity = [];
        foreach ($candidates as $box) {
            $quantity = (int) $box->pcs_quantity;
            $count = $countByQuantity[$quantity] ?? 0;
            if ($count >= intdiv($required, $quantity)) {
                continue;
            }
            // Any combination using later boxes of the same size can use the earlier ones instead.
            $countByQuantity[$quantity] = $count + 1;
            $eligible[] = $box;
            if ($quantity <= $remaining) {
                $selected[] = $box;
                $remaining -= $quantity;
                if ($remaining === 0) {
                    return [$selected, $required];
                }
            }
        }

        if (count($selected) === count($eligible)) {
            return [$selected, $required - $remaining];
        }

        // Build the best combination for each reachable total from newest to oldest.
        // Overwriting a total prefers the older box when either choice can reach it.
        $choices = [0 => null];
        foreach (array_reverse($eligible) as $box) {
            $quantity = (int) $box->pcs_quantity;
            foreach ($choices as $total => $suffix) {
                $next = $total + $quantity;
                if ($next <= $required) {
                    $choices[$next] = [$box, $suffix];
                }
            }
        }

        $best = max(array_keys($choices));
        $selected = [];
        for ($choice = $choices[$best]; $choice !== null; $choice = $choice[1]) {
            $selected[] = $choice[0];
        }

        return [$selected, $best];
    }
}
