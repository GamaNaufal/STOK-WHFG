<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Read-only shipping events, independent of active stock and the Redo window. */
class ShipmentReportService
{
    public const STATUSES = ['completed' => 'Selesai dikirim', 'reversed' => 'Dikembalikan / Redo',
        'cancelled' => 'Dibatalkan', 'mixed' => 'Perlu diperiksa'];

    private const EVENT_STATUS = "CASE WHEN MIN(status) = MAX(status) THEN MIN(status) ELSE 'mixed' END";
    private const LOCAL_SOURCES = ['withdrawals', 'picking', 'legacy'];

    public function filters(Request $request): array
    {
        $filters = app(WarehouseReportService::class)->filters($request);
        $request->validate(['status' => ['nullable', Rule::in(['completed', 'shipped', 'reversed', 'redone', 'cancelled', 'mixed'])]]);
        $filters['kind'] = 'shipments';
        $filters['status'] = !$request->exists('status') ? 'completed' : match ($filters['status']) {
            'shipped' => 'completed', 'redone' => 'reversed', default => $filters['status'],
        };
        return $filters;
    }

    private function text(string $expression): string
    {
        return 'CAST('.$expression.' AS '.(in_array(DB::getDriverName(), ['mysql', 'mariadb']) ? 'CHAR' : 'VARCHAR(100)').')';
    }

    private function concat(array $expressions): string
    {
        return DB::getDriverName() === 'sqlite' ? '('.implode(' || ', $expressions).')' : 'CONCAT('.implode(', ', $expressions).')';
    }

    private function select(Builder $query, array $columns): Builder
    {
        return $query->selectRaw(implode(', ', array_map(fn ($key, $value) => $value.' AS '.$key, array_keys($columns), $columns)));
    }

    private function completedLocalSessions(): Builder
    {
        return DB::table('delivery_pick_sessions as s')->where($this->localCompletionMarker(...));
    }

    private function localCompletionMarker(Builder $query): void
    {
        $query->whereNotNull('s.completed_at')->orWhereIn('s.completion_status', ['completed', 'redone'])->orWhere('s.status', 'completed');
    }

    private function legacyWithdrawals(): Builder
    {
        return DB::table('stock_withdrawals as w')
            ->leftJoin('delivery_pick_sessions as s', 's.id', '=', 'w.pick_session_id')
            ->whereNull('s.id');
    }

    private function localLines(string $source, string $projection, array $filters, ?array $keys, bool $pageSelection = false): Builder
    {
        $legacy = $source === 'legacy';
        $picking = $source === 'picking';
        if ($legacy) {
            $query = $this->legacyWithdrawals();
            $key = "CASE WHEN w.withdrawal_batch_id IS NOT NULL AND w.withdrawal_batch_id <> '' THEN ".
                $this->concat(["'local-b'", 'w.withdrawal_batch_id']).' ELSE '.$this->concat(["'local-w'", $this->text('w.id')]).' END';
        } else {
            $query = $this->completedLocalSessions();
            if ($picking) {
                $query->leftJoin('stock_withdrawals as w', 'w.pick_session_id', '=', 's.id')->whereNull('w.id');
            } else {
                $query->join('stock_withdrawals as w', 'w.pick_session_id', '=', 's.id');
            }
            $key = $this->concat(["'local-s'", $this->text('s.id')]);
        }
        $this->restrictLocalKeys($query, $legacy, $keys);
        if ($legacy && $pageSelection && ($filters['start_date'] !== '' || $filters['end_date'] !== '')) {
            $this->restrictLegacyDateCandidates($query, $filters);
        }
        if (! $legacy && (($filters['start_date'] ?? '') !== '' || ($filters['end_date'] ?? '') !== '')) {
            // A completed_at shared by every line can be filtered before grouping.
            // Historical sessions without it may span several withdrawal dates.
            $query->where(function ($query) use ($filters, $picking) {
                $this->dateRange($query, 's.completed_at', $filters);
                if (! $picking) {
                    $query->orWhereNull('s.completed_at');
                }
            });
        }

        $status = "CASE WHEN s.completion_status = 'redone' OR w.status = 'reversed' THEN 'reversed'
            WHEN w.deleted_at IS NOT NULL OR w.status = 'cancelled' THEN 'cancelled' ELSE 'completed' END";
        $selection = [
            'event_key' => $key, 'status' => $status, 'occurred_at' => 'COALESCE(s.completed_at, w.withdrawn_at)',
        ];
        $keyword = ($filters['q'] ?? '') !== '';
        $customer = $keyword || ($filters['customer_name'] ?? '') !== '';
        $part = $keyword || ($filters['part_number'] ?? '') !== '';
        $location = $keyword || ($filters['warehouse_location'] ?? '') !== '';
        $operator = ($filters['user_id'] ?? '') !== '';
        if ($projection === 'full' || ($projection === 'totals' && $picking) || ($projection === 'selection' && $part)) {
            $query->leftJoin('delivery_pick_items as i', function ($join) use ($picking) {
                $join->on('i.pick_session_id', '=', 's.id');
                if (! $picking) {
                    $join->on('i.box_id', '=', 'w.box_id');
                }
            });
        }
        if ($projection === 'selection') {
            if ($customer) {
                $query->leftJoin('delivery_orders as d', 'd.id', '=', 's.delivery_order_id');
                $selection['customer_name'] = "COALESCE(d.customer_name, '')";
            }
            if ($part) {
                $selection['part_number'] = "COALESCE(w.part_number, i.part_number, '')";
            }
            if ($location) {
                $selection['location'] = "COALESCE(w.warehouse_location, '')";
            }
            if ($operator) {
                $query->leftJoin('users as actor', 'actor.id', '=', DB::raw('COALESCE(w.user_id, s.created_by)'));
                $selection['actor_id'] = 'actor.id';
            }
            if ($keyword) {
                $query->leftJoin('boxes as b', 'b.id', '=', DB::raw($picking ? 'i.box_id' : 'w.box_id'));
                $selection += ['box_number' => "COALESCE(b.box_number, '')", 'notes' => "COALESCE(w.notes, '')",
                    'document_number' => $selection['part_number'],
                    'reference' => $legacy ? "COALESCE(w.withdrawal_batch_id, '')" : $this->concat(["'DO #'", $this->text('d.id')])];
            }

            return $this->select($query, $selection);
        }
        $totals = [
            'event_key' => $key, 'status' => $status, 'legacy' => $legacy ? '1' : '0',
            'pcs_quantity' => $projection === 'totals' && ! $picking ? 'w.pcs_quantity' : 'COALESCE(w.pcs_quantity, i.pcs_quantity, 0)',
            'box_quantity' => $projection === 'totals' && ! $picking ? 'w.box_quantity'
                : 'CASE WHEN w.id IS NOT NULL THEN w.box_quantity WHEN i.id IS NOT NULL THEN 1 ELSE 0 END',
        ];
        if ($projection === 'totals') {
            return $this->select($query, $totals);
        }

        $query->leftJoin('delivery_orders as d', 'd.id', '=', 's.delivery_order_id')
            ->leftJoin('boxes as b', 'b.id', '=', DB::raw($picking ? 'i.box_id' : 'w.box_id'))
            ->leftJoin('pallet_items as pi', 'pi.id', '=', 'w.pallet_item_id')->leftJoin('pallets as p', 'p.id', '=', 'pi.pallet_id')
            ->leftJoin('users as actor', 'actor.id', '=', DB::raw('COALESCE(w.user_id, s.created_by)'))
            ->leftJoin('users as scanner', 'scanner.id', '=', 'i.scanned_by');
        return $this->select($query, $totals + [
            'id' => 'COALESCE(w.id, i.id, s.id)', 'order_id' => 'd.id', 'session_id' => 's.id',
            'reference' => $legacy ? "COALESCE(w.withdrawal_batch_id, '')" : $this->concat(["'DO #'", $this->text('d.id')]),
            'customer_name' => "COALESCE(d.customer_name, '')", 'delivery_deadline' => 'd.delivery_date',
            'occurred_at' => 'COALESCE(s.completed_at, w.withdrawn_at)', 'started_at' => 's.started_at',
            'changed_at' => "CASE WHEN $status = 'reversed' THEN COALESCE(w.updated_at, s.updated_at) ELSE NULL END",
            'box_number' => "COALESCE(b.box_number, '')", 'part_number' => "COALESCE(w.part_number, i.part_number, '')",
            'identity_cycle' => 'b.identity_cycle',
            'document_number' => "COALESCE(w.part_number, i.part_number, '')",
            'pallet_number' => "COALESCE(p.pallet_number, '')", 'location' => "COALESCE(w.warehouse_location, '')",
            'actor_id' => 'actor.id', 'operator_name' => "COALESCE(actor.name, '')", 'scanned_at' => 'i.scanned_at',
            'scanner_name' => "COALESCE(scanner.name, '')", 'received_at' => 'NULL', 'placed_at' => 'NULL', 'placer_name' => "''",
            'notes' => "COALESCE(w.notes, '')", 'delivery_notes' => "COALESCE(d.notes, '')", 'approval_notes' => "COALESCE(s.approval_notes, '')",
            'line_pallet_id' => 'NULL', 'line_item_id' => 'NULL',
        ]);
    }

    private function completedExportPlans(): Builder
    {
        return DB::table('export_pallet_plans as plan')
            ->join('export_delivery_plans as d', 'd.id', '=', 'plan.export_delivery_plan_id')
            ->whereNotNull('plan.completed_at');
    }

    private function exportLines(string $projection, array $filters, ?array $keys): Builder
    {
        $query = $this->completedExportPlans();
        $this->dateRange($query, 'plan.completed_at', $filters);
        if ($keys !== null) {
            $query->whereIn('plan.id', $this->numericKeys($keys, 'export-p'));
        }

        $keyword = ($filters['q'] ?? '') !== '';
        $part = $keyword || ($filters['part_number'] ?? '') !== '';
        $location = $keyword || ($filters['warehouse_location'] ?? '') !== '';
        if ($projection !== 'selection' || $part || $location) {
            $query
            ->leftJoin('export_planned_pallets as p', 'p.export_pallet_plan_id', '=', 'plan.id')
            ->when($projection !== 'selection' || $part, fn ($query) => $query
                ->leftJoin('export_planned_pallet_items as i', 'i.export_planned_pallet_id', '=', 'p.id'))
            ->when($projection !== 'selection' || $keyword, fn ($query) => $query
                ->leftJoin('export_fulfillment_boxes as b', 'b.export_planned_pallet_item_id', '=', 'i.id'));
        }
        $eventKey = $this->concat(["'export-p'", $this->text('plan.id')]);
        if ($projection === 'selection') {
            $selection = ['event_key' => $eventKey, 'status' => "'completed'", 'occurred_at' => 'plan.completed_at'];
            if ($keyword || ($filters['customer_name'] ?? '') !== '') {
                $selection['customer_name'] = 'd.customer_name';
            }
            if ($part) {
                $selection['part_number'] = "COALESCE(i.part_number, '')";
            }
            if ($location) {
                $selection['location'] = "COALESCE(p.location_code, '')";
            }
            if (($filters['user_id'] ?? '') !== '') {
                $query->leftJoin('users as actor', 'actor.id', '=', 'plan.completed_by');
                $selection['actor_id'] = 'actor.id';
            }
            if ($keyword) {
                $this->joinExportDocumentPart($query);
                $selection += ['reference' => 'd.plan_code', 'box_number' => "COALESCE(b.box_number, '')", 'notes' => "''",
                    'document_number' => "COALESCE(di.document_part_number, di.part_number, i.part_number, '')"];
            }

            return $this->select($query, $selection);
        }
        $totals = [
            'event_key' => $eventKey, 'status' => "'completed'", 'legacy' => '0',
            'pcs_quantity' => 'COALESCE(b.pcs_quantity, 0)', 'box_quantity' => 'CASE WHEN b.id IS NULL THEN 0 ELSE 1 END',
        ];
        if ($projection === 'totals') {
            return $this->select($query, $totals);
        }

        $this->joinExportDocumentPart($query);
        $query->leftJoin('users as actor', 'actor.id', '=', 'plan.completed_by')
            ->leftJoin('users as scanner', 'scanner.id', '=', 'b.picking_verified_by')
            ->leftJoin('users as placer', 'placer.id', '=', 'b.placed_by');
        return $this->select($query, $totals + [
            'id' => 'COALESCE(b.id, plan.id)',
            'order_id' => 'd.id', 'session_id' => 'plan.id', 'reference' => 'd.plan_code', 'customer_name' => 'd.customer_name',
            'delivery_deadline' => 'd.delivery_deadline', 'occurred_at' => 'plan.completed_at', 'started_at' => 'plan.finalized_at', 'changed_at' => 'NULL',
            'box_number' => "COALESCE(b.box_number, '')",
            'identity_cycle' => 'b.identity_cycle',
            'part_number' => "COALESCE(i.part_number, '')", 'document_number' => "COALESCE(di.document_part_number, di.part_number, i.part_number, '')",
            'pallet_number' => 'COALESCE('.$this->text('p.position').", '')", 'location' => "COALESCE(p.location_code, '')",
            'actor_id' => 'actor.id', 'operator_name' => "COALESCE(actor.name, '')", 'scanned_at' => 'b.picking_verified_at',
            'scanner_name' => "COALESCE(scanner.name, '')", 'received_at' => 'b.first_received_at', 'placed_at' => 'b.placed_at',
            'placer_name' => "COALESCE(placer.name, '')", 'notes' => "''", 'delivery_notes' => "COALESCE(d.source_name, '')", 'approval_notes' => "''",
            'line_pallet_id' => 'p.id', 'line_item_id' => 'i.id',
        ]);
    }

    private function joinExportDocumentPart(Builder $query): void
    {
        $query->leftJoin('export_delivery_plan_items as di', fn ($join) => $join
            ->on('di.export_delivery_plan_id', '=', 'd.id')->on('di.part_setting_id', '=', 'i.part_setting_id'));
    }

    private function dateRange(Builder $query, string $column, array $filters): void
    {
        if (($filters['start_date'] ?? '') !== '') {
            $query->where($column, '>=', $filters['start_date'].' 00:00:00');
        }
        if (($filters['end_date'] ?? '') !== '') {
            $query->where($column, '<', \Carbon\CarbonImmutable::parse($filters['end_date'])->addDay()->toDateString().' 00:00:00');
        }
    }

    private function restrictLegacyDateCandidates(Builder $query, array $filters): void
    {
        $batches = DB::table('stock_withdrawals')->select('withdrawal_batch_id')->where('withdrawal_batch_id', '<>', '');
        $this->dateRange($batches, 'withdrawn_at', $filters);

        $batchLines = DB::table('stock_withdrawals')->select('id')->whereIn('withdrawal_batch_id', $batches);
        $singleLines = DB::table('stock_withdrawals')->select('id')
            ->where(fn (Builder $row) => $row->whereNull('withdrawal_batch_id')->orWhere('withdrawal_batch_id', ''));
        $this->dateRange($singleLines, 'withdrawn_at', $filters);

        // The branches are disjoint and can use their own indexes. Keep every batch line
        // so the event-level MIN date and status still decide eligibility.
        $query->joinSub($batchLines->unionAll($singleLines), 'eligible_withdrawals', 'eligible_withdrawals.id', '=', 'w.id');
    }

    private function numericKeys(array $keys, string $prefix): array
    {
        return array_values(array_map(fn ($key) => substr($key, strlen($prefix)), array_filter($keys,
            fn ($key) => str_starts_with($key, $prefix) && ctype_digit(substr($key, strlen($prefix))))));
    }

    private function restrictLocalKeys(Builder $query, bool $legacy, ?array $keys): void
    {
        if ($keys === null) {
            return;
        }
        if (! $legacy) {
            $query->whereIn('s.id', $this->numericKeys($keys, 'local-s'));

            return;
        }
        $batches = array_values(array_map(fn ($key) => substr($key, 7),
            array_filter($keys, fn ($key) => str_starts_with($key, 'local-b'))));
        $query->where(fn ($query) => $query->whereIn('w.withdrawal_batch_id', $batches)
            ->orWhere(fn ($query) => $query->whereIn('w.id', $this->numericKeys($keys, 'local-w'))
                ->where(fn ($query) => $query->whereNull('w.withdrawal_batch_id')->orWhere('w.withdrawal_batch_id', ''))));
    }

    public function lines(string $scope): Builder
    {
        return $this->shipmentLines($scope, 'full');
    }

    private function shipmentLines(string $scope, string $projection, array $filters = [], ?array $keys = null, bool $pageSelection = false): Builder
    {
        if ($scope === 'export') {
            $base = $this->exportLines($projection, $filters, $keys);
        } else {
            [$base, $picking, $legacy] = array_map(fn ($source) => $this->localLines($source, $projection, $filters, $keys, $pageSelection), self::LOCAL_SOURCES);
            $base->unionAll($picking)->unionAll($legacy);
        }

        return DB::query()->fromSub($base, 'shipment_lines');
    }

    public function operators(string $scope): Collection
    {
        return app(ReadCache::class)->remember('operators', $scope, fn () => $this->loadOperators($scope), lock: true);
    }

    private function loadOperators(string $scope): Collection
    {
        $users = User::query()->orderBy('name');
        if ($scope === 'export') {
            return $users->whereIn('id', $this->completedExportPlans()->select('plan.completed_by'))->get(['id', 'name']);
        }

        $withdrawals = DB::table('stock_withdrawals as w')
            ->leftJoin('delivery_pick_sessions as s', 's.id', '=', 'w.pick_session_id')
            ->whereColumn('w.user_id', 'users.id')
            ->where(fn ($query) => $query->whereNull('s.id')->orWhere($this->localCompletionMarker(...)))
            ->selectRaw('1');
        $fallback = $this->completedLocalSessions()
            ->leftJoin('stock_withdrawals as w', 'w.pick_session_id', '=', 's.id')
            ->whereColumn('s.created_by', 'users.id')->whereNull('w.user_id')->selectRaw('1');

        return $users->where(fn ($query) => $query->whereExists($withdrawals)->orWhereExists($fallback))->get(['id', 'name']);
    }

    private function identity(string $column): string
    {
        return match (DB::getDriverName()) {
            'mysql', 'mariadb', 'sqlite' => "HEX($column)",
            'pgsql' => "encode(convert_to($column, 'UTF8'), 'hex')",
            default => "CONVERT(VARCHAR(MAX), CONVERT(VARBINARY(MAX), $column), 2)",
        };
    }

    public function events(string $scope, ?array $keys = null, array $filters = []): Builder
    {
        return DB::query()->fromSub($this->shipmentLines($scope, 'full', $filters, $keys), 'l')->groupBy('event_key')
            ->select('event_key')->selectRaw("MIN(id) AS id, MIN(order_id) AS order_id, MIN(session_id) AS session_id,
                MIN(reference) AS reference, MIN(customer_name) AS customer_name, MIN(delivery_deadline) AS delivery_deadline,
                MIN(occurred_at) AS occurred_at, MIN(started_at) AS started_at, MAX(changed_at) AS changed_at,
                ".self::EVENT_STATUS." AS status, MAX(legacy) AS legacy,
                SUM(pcs_quantity) AS pcs_quantity, SUM(box_quantity) AS box_quantity,
                SUM(CASE WHEN status = 'completed' THEN pcs_quantity ELSE 0 END) AS shipped_pcs,
                SUM(CASE WHEN status = 'completed' THEN box_quantity ELSE 0 END) AS shipped_boxes,
                COUNT(DISTINCT CASE WHEN part_number <> '' THEN ".$this->identity('part_number')." ELSE NULL END) AS part_count,
                COUNT(DISTINCT CASE WHEN pallet_number <> '' THEN pallet_number ELSE NULL END) AS pallet_count,
                CASE WHEN COUNT(DISTINCT actor_id) > 1 THEN 'Beberapa operator' ELSE MIN(operator_name) END AS operator_name,
                MAX(notes) AS notes, MIN(delivery_notes) AS delivery_notes, MIN(approval_notes) AS approval_notes");
    }

    public function query(array $filters, ?string $event = null): Builder
    {
        $groups = $this->events($filters['scope'], $event === null ? null : [$event], $event === null ? $filters : []);
        if ($event !== null) {
            return DB::query()->fromSub($groups, 'events')->where('event_key', $event);
        }

        $this->filterEvents($groups, $filters);
        $query = DB::query()->fromSub($groups, 'events');
        $this->dateRange($query, 'occurred_at', $filters);

        return $query->orderByDesc('occurred_at')->orderByDesc('event_key');
    }

    public function selectedLines(array $filters, ?string $event = null): Builder
    {
        if ($event !== null) {
            return $this->shipmentLines($filters['scope'], 'full', keys: [$event])->where('event_key', $event);
        }

        $lines = $this->shipmentLines($filters['scope'], 'full', $filters);
        $lineFiltered = $filters['q'] !== '' || $filters['part_number'] !== '' || $filters['warehouse_location'] !== ''
            || $filters['customer_name'] !== '' || $filters['user_id'] !== '';
        if (! $lineFiltered && $filters['scope'] === 'export') {
            // Export has one completion timestamp and status per plan. Source date predicates
            // already select entire events, so a second grouped scan cannot change the result.
            return in_array($filters['status'], ['', 'completed'], true) ? $lines : $lines->whereRaw('1 = 0');
        }
        if (! $lineFiltered && $filters['status'] === '' && $filters['start_date'] === '' && $filters['end_date'] === '') {
            return $lines;
        }

        return $lines->whereIn('event_key', $this->selectedEvents($filters)->select('event_key'));
    }

    public function page(array $filters, int $size = 15): LengthAwarePaginator
    {
        $events = $this->pageEvents($filters)->orderByDesc('occurred_at')->orderByDesc('event_key');
        $connection = $events->getConnection();
        if ($connection instanceof MySqlConnection
            && version_compare($connection->getServerVersion(), $connection->isMaria() ? '10.2' : '8.0.2', '<')) {
            $page = $events->paginate($size);
        } else {
            $number = LengthAwarePaginator::resolveCurrentPage();
            $results = (clone $events)->select('*')->selectRaw('COUNT(*) OVER () AS filtered_total')->forPage($number, $size)->get();
            $total = $results->first()?->filtered_total ?? ($number === 1 ? 0 : $events->count());
            $page = new LengthAwarePaginator($results, (int) $total, $size, $number, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        }
        $keys = $page->getCollection()->pluck('event_key')->all();
        if ($keys !== []) {
            $rows = $this->events($filters['scope'], $keys)->get()->keyBy('event_key');
            // A write may remove an event between the two reads.
            $page->setCollection($page->getCollection()->map(fn ($row) => $rows->get($row->event_key))->filter()->values());
        }

        return $page;
    }

    private function pageEvents(array $filters): Builder
    {
        if ($filters['scope'] === 'export' && $filters['q'] === '' && $filters['part_number'] === ''
            && $filters['warehouse_location'] === '' && $filters['customer_name'] === '' && $filters['user_id'] === '') {
            // A completed export plan is already one event when no item or operator predicates apply.
            $plans = $this->exportLines('selection', $filters, null);
            if (! in_array($filters['status'], ['', 'completed'], true)) {
                $plans->whereRaw('1 = 0');
            }

            return DB::query()->fromSub($plans, 'event_selection');
        }

        return $this->selectedEvents($filters, pageSelection: true);
    }

    private function selectedEvents(array $filters, bool $pageSelection = false): Builder
    {
        $lines = $this->shipmentLines($filters['scope'], 'selection', $filters, pageSelection: $pageSelection);
        $groups = $lines->groupBy('event_key')->select('event_key')->selectRaw('MIN(occurred_at) AS occurred_at');
        $this->filterEvents($groups, $filters);
        $query = DB::query()->fromSub($groups, 'event_selection');
        $this->dateRange($query, 'occurred_at', $filters);

        return $query;
    }

    private function filterEvents(Builder $groups, array $filters): void
    {
        if ($filters['status'] !== '') {
            $groups->havingRaw(self::EVENT_STATUS.' = ?', [$filters['status']]);
        }
        if ($filters['customer_name'] !== '') {
            $groups->havingRaw('MIN(customer_name) LIKE ?', ['%'.$filters['customer_name'].'%']);
        }
        // Each filter can match a different line. The complete event remains in the report.
        foreach (['part_number' => 'part_number', 'warehouse_location' => 'location', 'user_id' => 'actor_id'] as $field => $column) {
            if ($filters[$field] !== '') {
                $operator = $field === 'user_id' ? '=' : 'LIKE';
                $value = $field === 'user_id' ? $filters[$field] : '%'.$filters[$field].'%';
                $groups->havingRaw("MAX(CASE WHEN {$column} {$operator} ? THEN 1 ELSE 0 END) = 1", [$value]);
            }
        }
        if ($filters['q'] !== '') {
            $pattern = '%'.$filters['q'].'%';
            $groups->havingRaw("(MIN(reference) LIKE ? OR MIN(customer_name) LIKE ? OR event_key LIKE ?
                OR MAX(CASE WHEN box_number LIKE ? OR part_number LIKE ? OR document_number LIKE ? OR location LIKE ?
                    OR notes LIKE ? THEN 1 ELSE 0 END) = 1)", array_fill(0, 8, $pattern));
        }
    }

    public function parts(array $filters, ?string $event = null): Builder
    {
        return DB::query()->fromSub($this->selectedLines($filters, $event), 'l')->where('part_number', '<>', '')
            ->groupBy('event_key', 'status')->groupByRaw($this->identity('part_number').', '.$this->identity('document_number'))
            ->select('event_key', 'status')->selectRaw('MIN(reference) AS reference, MIN(customer_name) AS customer_name,
                MIN(occurred_at) AS occurred_at, MIN(part_number) AS part_number, MIN(document_number) AS document_number,
                SUM(box_quantity) AS box_quantity, SUM(pcs_quantity) AS pcs_quantity')
            ->orderBy('event_key')->orderBy('part_number')->orderBy('document_number')->orderBy('status')
            ->orderByRaw($this->identity('MIN(part_number)').', '.$this->identity('MIN(document_number)'));
    }

    public function summary(string $scope): object
    {
        return app(ReadCache::class)->remember('shipments', $scope, fn () => $this->loadSummary($scope), lock: true);
    }

    private function loadSummary(string $scope): object
    {
        $totals = $this->shipmentLines($scope, 'totals')->groupBy('event_key')
            ->selectRaw(self::EVENT_STATUS." AS status, MAX(legacy) AS legacy,
                SUM(CASE WHEN status = 'completed' THEN pcs_quantity ELSE 0 END) AS shipped_pcs,
                SUM(CASE WHEN status = 'completed' THEN box_quantity ELSE 0 END) AS shipped_boxes");

        return DB::query()->fromSub($totals, 'events')->selectRaw("COUNT(*) AS total_events,
            COALESCE(SUM(CASE WHEN status = 'completed' AND legacy = 0 THEN 1 ELSE 0 END), 0) AS completed_deliveries,
            COALESCE(SUM(shipped_pcs), 0) AS shipped_pcs, COALESCE(SUM(shipped_boxes), 0) AS shipped_boxes,
            COALESCE(SUM(CASE WHEN status = 'reversed' THEN 1 ELSE 0 END), 0) AS redo_events,
            COALESCE(SUM(CASE WHEN legacy = 1 THEN 1 ELSE 0 END), 0) AS legacy_events")->first();
    }

    public static function reference(object $row): string
    {
        return ($row->reference ?? '') !== '' ? $row->reference : 'Catatan lama #'.($row->id ?? $row->event_key);
    }
}
