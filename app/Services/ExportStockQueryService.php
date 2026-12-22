<?php

namespace App\Services;

use App\Models\ExportMasterLocation;
use App\Models\ExportCustomer;
use App\Models\ExportPickingIssue;
use App\Models\ExportPlannedPalletItem;
use App\Models\ExportStockBox;
use App\Models\ExportStockPallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExportStockQueryService
{
    public const LIST_RELATIONS = ['currentPallet.plannedPallet', 'fulfillment.allocationNotice', 'fulfillment.plannedItem.pallet.palletPlan.deliveryPlan', 'pendingReturn.delivery'];

    private const BOX_SORTS = ['box_number', 'part', 'pcs', 'received', 'location', 'status'];
    private const PALLET_SORTS = ['pallet', 'location', 'category', 'total_box', 'total_pcs'];

    public function filters(Request $request): array
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:100',
            'part_number' => 'nullable|string|max:100',
            'customer' => ['nullable', 'string', 'regex:/^customer:([1-9][0-9]*)$/D', 'max:100'],
            'delivery_status' => ['nullable', Rule::in(['with_delivery', 'without_delivery'])],
            'pcs_per_box' => 'nullable|integer|min:1|max:4294967295',
            'status' => ['nullable', Rule::in(['stored', 'pending', 'spare', 'reserved', 'free', 'in_progress'])],
            'mode' => ['nullable', Rule::in(['box', 'pallet'])],
            'sort' => 'nullable|string|max:30',
            'box_sort' => 'nullable|string|max:30',
            'location_id' => ['nullable', 'integer', 'min:1', Rule::exists('master_locations', 'id')->where('scope', ExportMasterLocation::MASTER_SCOPE)],
        ], ['customer.regex' => 'Pilih customer dari Master Customer.']);

        $customer = $data['customer'] ?? '';
        if ($customer !== '' && (! app(ExportCustomerStockPolicy::class)->ready()
            || ! ExportCustomer::whereKey(substr($customer, 9))->exists())) {
            throw ValidationException::withMessages(['customer' => 'Customer tidak ditemukan di Master Customer. Pilih kembali customer.']);
        }

        // Older bookmarked reservation/placement filters belong to spare stock.
        $status = $data['status'] ?? '';
        if (in_array($status, ['pending', 'reserved'], true)) {
            $status = 'spare';
        }

        $mode = $data['mode'] ?? 'box';

        return ['q' => trim($data['q'] ?? ''), 'part_number' => trim($data['part_number'] ?? ''), 'pcs_per_box' => $data['pcs_per_box'] ?? null, 'status' => $status,
            'customer' => $customer, 'delivery_status' => $data['delivery_status'] ?? '',
            'mode' => $mode,
            'sort' => $this->normalizeSort($data['sort'] ?? '', $mode === 'pallet' ? self::PALLET_SORTS : self::BOX_SORTS),
            'box_sort' => $this->normalizeSort($data['box_sort'] ?? '', self::BOX_SORTS),
            'location_id' => ! empty($data['location_id']) ? (int) $data['location_id'] : null];
    }

    private function normalizeSort(string $sort, array $columns): string
    {
        $column = substr($sort, 0, (int) strrpos($sort, '_'));

        return in_array($column, $columns, true) && in_array($sort, [$column.'_asc', $column.'_desc'], true) ? $sort : '';
    }

    public function orderBoxes(Builder $query, string $sort): Builder
    {
        if ($sort === '') {
            return $query;
        }

        $direction = str_ends_with($sort, '_desc') ? 'desc' : 'asc';
        $column = substr($sort, 0, (int) strrpos($sort, '_'));
        $query->reorder();

        if ($column === 'location') {
            $location = ExportStockPallet::select('location_code')->whereColumn('id', 'export_stock_boxes.current_pallet_id');
            $query->orderByRaw('CASE WHEN export_stock_boxes.current_pallet_id IS NULL THEN 1 ELSE 0 END')
                ->orderBy($location, $direction);
        } elseif ($column === 'status') {
            $query->withExists(['fulfillment as sort_ready' => fn ($q) => $q
                ->whereHas('plannedItem.pallet', fn ($pallet) => $pallet->whereNotNull('ready_at'))])
                ->withExists('fulfillment as sort_reserved')
                ->orderBy('sort_ready', $direction)->orderBy('sort_reserved', $direction)->orderBy('state', $direction);
        } else {
            $query->orderBy(match ($column) {
                'box_number' => 'box_number',
                'part' => 'part_number',
                'pcs' => 'pcs_quantity',
                default => 'first_received_at',
            }, $direction);
        }

        return $query->orderBy('export_stock_boxes.id');
    }

    public function boxes(array $filters): Builder
    {
        $query = ExportStockBox::query()->whereIn('state', ['received', 'stored'])->with(self::LIST_RELATIONS);
        if (app(ExportCustomerStockPolicy::class)->ready()) $query->with('customerReservation.customer');

        $query = $this->forCustomer($query, $filters['customer'] ?? '');

        return $this->searchBoxes($query, $filters['q'])
            ->when($filters['pcs_per_box'] ?? null, fn ($q, $pcs) => $q->where('pcs_quantity', $pcs))
            ->when(($filters['part_number'] ?? '') !== '', function ($query) use ($filters) {
                // Readiness links identify one part/capacity, typing clears pcs_per_box in the browser.
                if ($filters['pcs_per_box'] ?? null) return $query->where('part_number', $filters['part_number']);
                $text = strtr(mb_strtolower($filters['part_number']), ['!' => '!!', '%' => '!%', '_' => '!_']);

                return $query->whereRaw("LOWER(export_stock_boxes.part_number) LIKE ? ESCAPE '!'", ['%'.$text.'%']);
            })
            ->when($filters['status'] !== '', fn ($q) => $this->applyStatus($q, $filters['status']))
            ->when(($filters['delivery_status'] ?? '') !== '', fn ($q) => ($filters['delivery_status'] === 'with_delivery')
                ? $q->whereHas('fulfillment') : $q->whereDoesntHave('fulfillment'))
            // A reservation is a future destination; it must not change physical stock filters.
            ->when($filters['location_id'], fn ($q, $id) => $q->whereHas('currentPallet', fn ($p) => $p->where('master_location_id', $id)))
            ->orderBy('first_received_at')->orderBy('id');
    }

    public function searchBoxes(Builder $query, string $search): Builder
    {
        if ($search === '') {
            return $query;
        }

        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $query->where(function (Builder $boxes) use ($search, $pattern) {
            $boxes->whereRaw("box_number LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("part_number LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('currentPallet', function (Builder $pallets) use ($search, $pattern) {
                    $pallets->whereRaw("location_code LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('plannedPallet.palletPlan.deliveryPlan', fn (Builder $deliveries) => $deliveries
                            ->whereRaw("plan_code LIKE ? ESCAPE '!'", [$pattern]));

                    if (preg_match('/^pallet\s*(\d+)$/i', $search, $matches)) {
                        $pallets->orWhereHas('plannedPallet', fn (Builder $plans) => $plans->where('position', (int) $matches[1]));
                    } elseif (preg_match('/^pallet\s+cadangan$/i', $search)) {
                        $pallets->orWhereNull('export_planned_pallet_id');
                    }
                });

            if (preg_match('/^(?:PLT-EXP-(\d{3,18})|EX-(\d{6,18}))$/iD', $search, $palletCode)) {
                $boxes->orWhere('current_pallet_id', (int) ($palletCode[1] !== '' ? $palletCode[1] : $palletCode[2]));
            }
        });
    }

    /** Customer ownership and a delivery commitment are independent, count their union once. */
    public function forCustomer(Builder $query, string $customer): Builder
    {
        if ($customer === '') return $query;
        $id = (int) substr($customer, 9);

        return $query->where(fn ($q) => $q
            ->whereHas('customerReservation', fn ($reservation) => $reservation->where('export_customer_id', $id))
            ->orWhereHas('fulfillment.plannedItem.pallet.palletPlan.deliveryPlan.customerLink', fn ($link) => $link->where('export_customer_id', $id)));
    }

    public function freeBoxes(Builder $query): Builder
    {
        return $query->eligible()->where('state', 'stored')
            ->where(fn ($box) => $box->whereNull('expired_status')->orWhere('expired_status', '<>', 'handled'))
            ->whereDoesntHave('fulfillment')
            ->whereHas('currentPallet', fn ($pallet) => $pallet->whereNull('retired_at')
                ->whereNull('export_planned_pallet_id')->whereNotNull('master_location_id'))
            ->whereNotIn('box_number', ExportPickingIssue::open()->select('box_number'));
    }

    private function applyStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'free' => $this->freeBoxes($query),
            'in_progress' => $query->stockCategory('spare')
                ->where(fn ($box) => $box->where('state', 'received')->orWhereHas('fulfillment')),
            default => $query->stockCategory($status),
        };
    }

    public function overviewCounts(array $filters): array
    {
        // Keep the customer, part, search and physical location, count before category selection.
        $active = $this->boxes(array_replace($filters, ['status' => '', 'delivery_status' => '']))->withoutEagerLoads()->reorder();
        $stored = $this->applyStatus(clone $active, 'stored')->count();
        $totals = (clone $active)->selectRaw('COUNT(*) AS box_count, COALESCE(SUM(pcs_quantity), 0) AS pcs')->first();
        $committed = (clone $active)->whereHas('fulfillment')->selectRaw('COUNT(*) AS box_count, COALESCE(SUM(pcs_quantity), 0) AS pcs')->first();

        return [
            'total' => (int) $totals->box_count,
            'total_pcs' => (int) $totals->pcs,
            'with_delivery' => (int) $committed->box_count,
            'with_delivery_pcs' => (int) $committed->pcs,
            'without_delivery' => (int) $totals->box_count - (int) $committed->box_count,
            'without_delivery_pcs' => (int) $totals->pcs - (int) $committed->pcs,
            'stored' => $stored,
            'spare' => (int) $totals->box_count - $stored,
            'free' => $this->applyStatus(clone $active, 'free')->count(),
            'in_progress' => $this->applyStatus(clone $active, 'in_progress')->count(),
        ];
    }

    public function groups(array $filters)
    {
        $query = $this->boxes($filters)->withoutEagerLoads()->reorder()->select('current_pallet_id')
            ->selectRaw('COUNT(*) AS matched_box_count, SUM(pcs_quantity) AS matched_pcs_quantity')
            ->groupBy('current_pallet_id')
            ->with(['currentPallet' => fn ($p) => $p->withCount('boxes')->with('plannedPallet.palletPlan.deliveryPlan')]);

        $sort = $filters['sort'] ?? '';
        $direction = str_ends_with($sort, '_desc') ? 'desc' : 'asc';
        $column = substr($sort, 0, (int) strrpos($sort, '_'));
        if (in_array($column, ['pallet', 'location', 'category'], true)) {
            $query->leftJoin('export_stock_pallets as physical', 'physical.id', '=', 'export_stock_boxes.current_pallet_id');
            if ($column !== 'location') {
                $query->leftJoin('export_planned_pallets as planned', 'planned.id', '=', 'physical.export_planned_pallet_id');
            }
        }

        match ($column) {
            'pallet' => $query->orderByRaw('CASE WHEN current_pallet_id IS NULL THEN 1 ELSE 0 END')
                ->orderByRaw("MIN(CASE WHEN planned.position IS NULL THEN 1 ELSE 0 END) {$direction}")
                ->orderByRaw("MIN(planned.position) {$direction}")->orderBy('current_pallet_id', $direction),
            'location' => $query->orderByRaw('CASE WHEN MIN(physical.location_code) IS NULL THEN 1 ELSE 0 END')
                ->orderByRaw("MIN(physical.location_code) {$direction}"),
            'category' => $query->orderByRaw("MAX(CASE WHEN planned.ready_at IS NOT NULL THEN 1 ELSE 0 END) {$direction}"),
            'total_box' => $query->orderBy('matched_box_count', $direction),
            'total_pcs' => $query->orderBy('matched_pcs_quantity', $direction),
            default => $query->orderByRaw('CASE WHEN current_pallet_id IS NULL THEN 1 ELSE 0 END'),
        };
        if ($column !== 'pallet') {
            $query->orderBy('current_pallet_id');
        }

        return $query;
    }

    public function reservations(array $filters, array $physicalPalletIds)
    {
        $stockIds = $this->boxes($filters)->withoutEagerLoads()->reorder()
            ->where(function ($query) use ($physicalPalletIds) {
                $query->whereIn('current_pallet_id', array_filter($physicalPalletIds));
                if (in_array(null, $physicalPalletIds, true)) {
                    $query->orWhereNull('current_pallet_id');
                }
            })->select('export_stock_boxes.id');

        return ExportPlannedPalletItem::join('export_fulfillment_boxes as reservation', 'reservation.export_planned_pallet_item_id', '=', 'export_planned_pallet_items.id')
            ->join('export_stock_boxes as stock', 'stock.id', '=', 'reservation.export_stock_box_id')
            ->whereIn('stock.id', $stockIds)
            ->select('stock.current_pallet_id', 'export_planned_pallet_items.export_planned_pallet_id')
            ->selectRaw('COUNT(*) AS reserved_box_count')
            ->groupBy('stock.current_pallet_id', 'export_planned_pallet_items.export_planned_pallet_id')
            ->with('pallet.palletPlan.deliveryPlan')->get()
            ->groupBy(fn ($reservation) => $reservation->current_pallet_id ?? 'unplaced');
    }

    public function locationOptions()
    {
        return ExportMasterLocation::whereHas('stockPallet', fn ($p) => $p->whereHas('boxes'))
            ->orderBy('code')->get(['id', 'code']);
    }
}
