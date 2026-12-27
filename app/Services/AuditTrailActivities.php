<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Support\AuditCatalog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AuditTrailActivities
{
    public function __construct(private readonly AuditTrailSearch $search) {}

    // Only these types can participate in an activity with more than one record.
    private const GROUP_TYPES = [
        'other', 'export_stock_admin', 'export_receiving_batch', 'export_stock_receipt',
        'export_stock_placement', 'box_pallet_moved', 'export_customer_stock', 'expired_box',
        'export_expired_box', 'stock_withdrawal', 'delivery_pick', 'delivery_redo',
    ];

    private const GROUP_CANDIDATE = "CASE type
        WHEN 'other' THEN action IN ('box_deleted_by_stock_view', 'pallet_deleted_by_stock_view')
        WHEN 'export_stock_admin' THEN action = 'deleted'
        WHEN 'export_receiving_batch' THEN action = 'processed'
        WHEN 'export_stock_receipt' THEN action = 'received'
        WHEN 'export_stock_placement' THEN action = 'placed'
        WHEN 'box_pallet_moved' THEN action = 'box_moved_batch'
        WHEN 'export_customer_stock' THEN action IN ('reserved', 'owner_changed', 'released')
        WHEN 'expired_box' THEN 1
        WHEN 'export_expired_box' THEN 1
        WHEN 'stock_withdrawal' THEN action IN ('completed', 'reversed')
        WHEN 'delivery_pick' THEN action = 'completed'
        WHEN 'delivery_redo' THEN action IN ('redo', 'not_full_restored')
        ELSE 0 END";

    public function paginate(array $filters, int $limit = 50, ?int $knownTotal = null): LengthAwarePaginator
    {
        $page = $knownTotal === null ? app(AuditReadIndex::class)->paginate($filters, $limit) : null;

        return $page === null ? $this->paginateSource($filters, $limit, $knownTotal) : $this->hydrate($page, ($filters['q'] ?? '') === '');
    }

    public function paginateSource(array $filters, int $limit = 50, ?int $knownTotal = null): LengthAwarePaginator
    {
        if (($filters['q'] ?? '') === '') {
            $page = $this->pageWithoutSearch($filters, $limit, $knownTotal);
        } else {
            $number = Paginator::resolveCurrentPage();
            $groups = $this->matchingActivities($filters, exactReference: true);
            $matches = DB::query()->fromSub($this->representatives(clone $groups), 'matches')
                ->orderByDesc('activity_at')->orderByDesc('representative_id')->forPage($number, $limit);

            if ($this->supportsWindowFunctions($groups)) {
                $results = $matches->select('matches.*')->selectRaw('COUNT(*) OVER () AS filtered_total')->get();
                $total = $results->first()?->filtered_total
                    ?? ($number === 1 ? 0 : DB::query()->fromSub($groups, 'matches')->count());
            } else {
                $total = DB::query()->fromSub($groups, 'matches')->count();
                $results = ($number - 1) * $limit < $total ? $matches->get() : collect();
            }

            $page = new Paginator($results, (int) $total, $limit, $number, ['path' => Paginator::resolveCurrentPath()]);
        }

        return $this->hydrate($page);
    }

    private function hydrate(LengthAwarePaginator $page, bool $zeroUngroupedBoxes = false): LengthAwarePaginator
    {
        if ($page->isEmpty()) {
            return $page;
        }

        $logs = AuditLog::with('user:id,name')->whereKey($page->getCollection()->pluck('representative_id')->all())
            ->select(['id', 'created_at', 'type', 'action', 'model', 'model_id', 'user_id', 'description'])
            ->selectRaw(collect(['total_box_quantity', 'box_count', 'total_boxes', 'box_quantity', 'total_pcs_quantity',
                'pcs_quantity', 'total_pcs', 'delivery_order_id', 'part_number', 'plan_code', 'reference', 'warehouse_location',
                'location', 'box_number', 'pallet_number', 'customer_name', 'from_location', 'to_location', 'found', 'present', 'missing'])
                ->map(fn ($key) => $this->jsonValue('audit_logs', $key).' AS snapshot_'.$key)->implode(', '))
            ->when($zeroUngroupedBoxes, fn ($query) => $query->selectRaw('('.self::GROUP_CANDIDATE.') AS group_candidate'))
            ->get()->keyBy('id');

        return $page->through(function ($activity) use ($logs, $zeroUngroupedBoxes) {
            $log = $logs[$activity->representative_id];
            $log->activity_key = $activity->activity_key;
            $log->activity_box_count = $zeroUngroupedBoxes && ! $log->group_candidate ? 0 : (int) $activity->box_count;
            $log->snapshot_box_count = $log->snapshot_total_box_quantity ?? $log->snapshot_box_count ?? $log->snapshot_total_boxes ?? $log->snapshot_box_quantity;
            $log->activity_member_count = (int) $activity->member_count;

            return $log;
        });
    }

    private function pageWithoutSearch(array $filters, int $limit, ?int $knownTotal): Paginator
    {
        $grouped = $this->matchingActivities($filters, true);
        $single = $this->singleRecords($filters);
        $number = Paginator::resolveCurrentPage();
        $offset = ($number - 1) * $limit;
        $first = (clone $single)->selectRaw("CONCAT('record:', id) AS activity_key, id AS representative_id,
            created_at AS activity_at, 1 AS member_count, 0 AS box_count")
            ->orderByDesc('created_at')->orderByDesc('id')->limit($offset + $limit);
        $representatives = $this->representatives(clone $grouped);
        $windowTotal = $knownTotal === null && $this->supportsWindowFunctions($grouped);
        if ($windowTotal) {
            [$conditions, $bindings] = $this->filter($filters);
            $first->selectRaw('0 AS group_adjustment');
            // Raw rows can be counted on an index. Correct that total only where multiple
            // matching rows collapse to the same activity, even across the filter boundary.
            if ($conditions === '') {
                $representatives->selectRaw('1 - CAST(COUNT(*) AS SIGNED) AS group_adjustment');
            } else {
                $representatives->selectRaw("1 - CAST(SUM(CASE WHEN {$conditions} THEN 1 ELSE 0 END) AS SIGNED) AS group_adjustment", $bindings);
            }
        }
        $union = DB::query()->fromSub($first, 'records')->unionAll($representatives);
        $query = DB::query()->fromSub($union, 'activities')->orderByDesc('activity_at')
            ->orderByDesc('representative_id')->forPage($number, $limit);

        if ($windowTotal) {
            $results = $query->select('activities.*')->selectRaw('SUM(group_adjustment) OVER () AS total_adjustment')->get();
            if ($results->isNotEmpty()) {
                $rawRows = DB::table('audit_logs')->when($conditions !== '', fn ($query) => $query->whereRaw($conditions, $bindings));
                $total = $rawRows->count() + (int) $results->first()->total_adjustment;
            } else {
                $total = $number === 1 ? 0 : (clone $single)->count() + DB::query()->fromSub($grouped, 'groups')->count();
            }
        } else {
            $total = $knownTotal ?? ((clone $single)->count() + DB::query()->fromSub($grouped, 'groups')->count());
            $results = $offset < $total ? $query->get() : collect();
        }

        return new Paginator($results, $total, $limit, $number, ['path' => Paginator::resolveCurrentPath()]);
    }

    private function supportsWindowFunctions(Builder $query): bool
    {
        $connection = $query->getConnection();

        return ! ($connection instanceof MySqlConnection)
            || version_compare($connection->getServerVersion(), $connection->isMaria() ? '10.2' : '8.0.2', '>=');
    }

    private function representatives(Builder $groups): Builder
    {
        return $groups
            ->selectRaw('COALESCE(MAX(CASE WHEN preferred THEN id END), MAX(id)) AS representative_id')
            ->selectRaw('MAX(created_at) AS activity_at, COUNT(*) AS member_count, SUM(box_count) AS box_count');
    }

    /** Export all audit records that belong to the activities found by a search. */
    public function searchExport(array $filters): EloquentBuilder
    {
        $activities = $this->matchingActivities($filters, exactReference: true);
        $ids = DB::query()->fromSub($this->entries(), 'entries')
            ->whereIn('activity_key', $activities)->select('id');

        return AuditLog::query()->whereIn('id', $ids);
    }

    /** Apply the same grouping to a bounded export batch, even across Excel sheet boundaries. */
    public function exportKeys(Collection $logs): Collection
    {
        $ids = $logs->whereIn('type', self::GROUP_TYPES)->pluck('id')->filter();
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::query()->fromSub($this->entries(true)->whereIntegerInRaw('audit_logs.id', $ids), 'entries')
            ->pluck('activity_key', 'id');
    }

    public function exportQuery(array $filters): EloquentBuilder
    {
        [$conditions] = $this->filter($filters);

        return $conditions === '' && ($filters['q'] ?? '') === ''
            ? AuditLog::query() : $this->searchExport($filters);
    }

    /** Stream only IDs in the same activity order as the report. Keep the entire matching batch. */
    public function exportMembership(array $filters): Builder
    {
        $searching = ($filters['q'] ?? '') !== '';
        $groups = $this->representatives($this->matchingActivities($filters, ! $searching, exactReference: true));
        $members = $this->entries(! $searching);
        [$conditions, $bindings] = $this->filter($filters, 'audit_logs.');
        $members->selectRaw($conditions === '' ? '1 AS in_filter' : "CASE WHEN {$conditions} THEN 1 ELSE 0 END AS in_filter", $bindings);
        if ($searching) {
            $this->search->addMatchColumn($members, $filters['q']);
        }
        $selection = DB::query()->fromSub($groups, 'g')
            ->joinSub($members, 'm', 'm.activity_key', '=', 'g.activity_key')
            ->select(['g.activity_at', 'g.representative_id', 'g.activity_key', 'm.id', 'm.in_filter'])
            ->selectRaw($searching ? 'm.matches_search' : '1 AS matches_search');
        if (! $searching) {
            $selection->unionAll($this->singleRecords($filters)->selectRaw(
                "created_at AS activity_at, id AS representative_id, CONCAT('record:', id) AS activity_key, id, 1 AS in_filter, 1 AS matches_search"
            ));
        }

        return DB::query()->fromSub($selection, 'matched')
            ->orderByDesc('activity_at')->orderByDesc('representative_id')->orderBy('id');
    }

    private function matchingActivities(array $filters, bool $groupsOnly = false, bool $exactReference = false): Builder
    {
        $entries = $this->entries($groupsOnly);
        $term = $filters['q'] ?? '';
        $key = null;
        $byId = $exactReference && preg_match('/^#([0-9]{1,18})$/D', $term, $match);
        if ($byId) {
            $id = (int) $match[1];
            $reference = $this->entries()->where('audit_logs.id', $id)->first();
            if ($reference === null) {
                $entries->whereRaw('1 = 0');
            } else {
                $key = $reference->activity_key;
                $entries = str_starts_with($key, 'record:')
                    ? $entries->where('audit_logs.id', $id)
                    : $this->activitySource($key, $reference->type);
            }
        } elseif ($term !== '') {
            $this->search->addMatchColumn($entries, $term);
        }
        $activities = DB::query()->fromSub($entries, 'entries')->groupBy('activity_key')->select('activity_key');
        if ($key !== null) {
            $activities->where('activity_key', $key);
        }
        [$conditions, $bindings] = $this->filter($filters);
        if ($conditions !== '') {
            $activities->havingRaw("MAX(CASE WHEN {$conditions} THEN 1 ELSE 0 END) = 1", $bindings);
        }
        if ($term !== '' && ! $byId) {
            $activities->havingRaw('MAX(matches_search) = 1');
        }

        return $activities;
    }

    public function summary(array $filters): array
    {
        $searching = ($filters['q'] ?? '') !== '';
        $activities = $this->matchingActivities($filters, ! $searching, exactReference: true);
        $metrics = [
            'stock_inputs' => "type IN ('stock_input','export_stock_receipt','export_receiving_batch')",
            'stock_withdrawals' => "type IN ('stock_withdrawal','delivery_pick','delivery_pickup','export_fulfillment') AND action = 'completed'",
            'delivery_redos' => "type = 'delivery_redo' OR (type = 'stock_withdrawal' AND action = 'reversed')",
        ];
        foreach ($metrics as $metric => $condition) {
            $activities->selectRaw("MAX(CASE WHEN {$condition} THEN 1 ELSE 0 END) AS {$metric}");
        }
        $singles = $this->singleRecords($filters)->selectRaw('COUNT(*) AS total_actions');
        $summary = DB::query()->fromSub($activities, 'activities')->selectRaw('COUNT(*) AS total_actions');
        foreach ($metrics as $metric => $condition) {
            $summary->selectRaw("COALESCE(SUM({$metric}), 0) AS {$metric}");
            $singles->selectRaw("COALESCE(SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END), 0) AS {$metric}");
        }

        $totals = DB::query()->fromSub($searching ? $summary : $summary->unionAll($singles), 'counts');
        foreach (['total_actions', ...array_keys($metrics)] as $metric) {
            $totals->selectRaw("SUM({$metric}) AS {$metric}");
        }

        return array_map('intval', (array) $totals->first());
    }

    /** @return Collection<int, AuditLog> */
    public function members(AuditLog $log): Collection
    {
        $indexed = app(AuditReadIndex::class)->keyFor($log->id);
        $key = $indexed ?? $this->entries()->where('audit_logs.id', $log->id)->first()->activity_key;
        $log->activity_key = $key;
        if (str_starts_with($key, 'record:')) {
            $log->loadMissing('user:id,name');
            $log->activity_member_count = 1;

            return collect([$log]);
        }

        $ids = $indexed === null
            ? DB::query()->fromSub($this->activitySource($key, $log->type), 'entries')->where('activity_key', $key)->select('id')
            : DB::table('audit_read_members')->where('activity_key', $key)->select('audit_id');

        $members = AuditLog::with('user')->whereIn('id', $ids)->orderBy('id')->get();
        $log->activity_member_count = $members->count();

        return $members;
    }

    /** Only follow explicit references. A reused label or a nearby timestamp cannot establish identity. */
    public function related(AuditLog $log, Collection $members): Collection
    {
        $values = $log->getNewValuesArray();
        $session = $log->model === 'DeliveryPickSession' ? $log->model_id
            : (in_array($log->type, ['delivery_assignment', 'delivery_pick', 'delivery_issue'], true) ? ($values['pick_session_id'] ?? null) : null);
        $query = AuditLog::with('user:id,name')->whereIntegerNotInRaw('id', $members->pluck('id'));
        if (is_numeric($session) && $session > 0) {
            $query->where('model', 'DeliveryPickSession')->where('model_id', $session)
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('type', 'delivery_pick')->whereIn('action', ['started', 'cancelled', 'terminated', 'timed_out']))
                    ->orWhere(fn ($q) => $q->where('type', 'stock_withdrawal')->whereIn('action', ['completed', 'reversed'])));
            if ($log->type === 'delivery_issue' && $log->model_id) {
                $query->orWhere(fn ($q) => $q->where('type', 'delivery_issue')->where('model_id', $log->model_id)->where('id', '!=', $log->id));
            }
        } elseif ($log->model_id && in_array($log->type, [
            'not_full_box', 'export_not_full', 'delivery_issue', 'export_picking_issue', 'stock_opname', 'export_stock_opname',
            'export_delivery_plan', 'export_pallet_plan', 'export_allocation_notice',
        ], true)) {
            $query->where('model', $log->model)->where('model_id', $log->model_id)->where('type', $log->type);
        } else {
            return collect();
        }

        return $query->orderByDesc('id')->limit(30)->get();
    }

    private function activitySource(string $key, string $type): Builder
    {
        $source = $this->entries(true);
        // An activity prefix can only be emitted by these source types.
        [$prefix, $reference] = explode(':', $key, 2);
        $types = match ($prefix) {
            'delete-local' => ['other'],
            'delete-export' => ['export_stock_admin'],
            'receive-export' => ['export_receiving_batch', 'export_stock_receipt'],
            'place-export' => ['export_stock_placement'],
            'move-box' => ['box_pallet_moved'],
            'owner-export' => ['export_customer_stock'],
            'expired' => [$type],
            'delivery-complete' => ['stock_withdrawal', 'delivery_pick'],
            'delivery-redo' => ['stock_withdrawal', 'delivery_redo'],
        };
        $source->whereIn('audit_logs.type', $types);
        if (in_array($prefix, ['delivery-complete', 'delivery-redo'], true)) {
            $source->where('audit_logs.model', 'DeliveryPickSession')->where('audit_logs.model_id', $reference);
        }
        return $source;
    }

    private function singleRecords(array $filters): Builder
    {
        $query = DB::table('audit_logs')->whereRaw('('.self::GROUP_CANDIDATE.') = 0');
        [$conditions, $bindings] = $this->filter($filters);
        if ($conditions !== '') {
            $query->whereRaw($conditions, $bindings);
        }

        return $query;
    }

    public function filter(array $filters, string $prefix = ''): array
    {
        [$conditions, $bindings] = AuditCatalog::conditions($filters, $prefix);
        foreach (['type', 'action', 'user_id'] as $column) {
            if ($column === 'user_id' && ($filters[$column] ?? '') === 'system') {
                $conditions[] = $prefix.'user_id IS NULL';
                continue;
            }
            if (! empty($filters[$column])) {
                $conditions[] = $prefix.$column.' = ?';
                $bindings[] = $filters[$column];
            }
        }
        if (! empty($filters['start_date'])) {
            $conditions[] = $prefix.'created_at >= ?';
            $bindings[] = $filters['start_date'].' 00:00:00';
        }
        if (! empty($filters['end_date'])) {
            $conditions[] = $prefix.'created_at <= ?';
            $bindings[] = $filters['end_date'].' 23:59:59';
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    public function indexEntries(): Builder
    {
        $query = $this->entries();
        if (DB::getDriverName() === 'sqlite') {
            $query->selectRaw($this->search->sqliteIndexText().' AS search_text');
        } else {
            $query->addSelect('audit_logs.old_values', 'audit_logs.new_values', 'audit_logs.description');
        }

        return $query;
    }

    private function entries(bool $groupsOnly = false): Builder
    {
        $log = 'audit_logs';
        $batch = $this->jsonValue($log, 'batch_reference');
        $reference = $this->jsonValue($log, 'activity_reference');
        $withdrawalBoxCount = $this->jsonValue($log, 'total_box_quantity');
        $expiredHeader = $this->expiredHeader();

        // Join through the received stock ID, which is unique over all receiving batch items.
        return DB::table($log)
            ->when($groupsOnly, fn ($query) => $query->whereIn('audit_logs.type', self::GROUP_TYPES)
                ->whereRaw('('.self::GROUP_CANDIDATE.') = 1'))
            ->leftJoin('export_receiving_batch_items as receipt', function ($join) {
                $join->on('receipt.export_stock_box_id', '=', 'audit_logs.model_id')
                    ->where('audit_logs.type', 'export_stock_receipt')
                    ->where('audit_logs.action', 'received')
                    ->where('audit_logs.model', 'ExportStockBox');
            })
            ->select(['audit_logs.id', 'audit_logs.created_at', 'audit_logs.type', 'audit_logs.action', 'audit_logs.user_id', 'audit_logs.model'])
            ->selectRaw("
                CASE
                    WHEN type = 'other' AND action IN ('box_deleted_by_stock_view', 'pallet_deleted_by_stock_view')
                        AND {$batch} IS NOT NULL
                        THEN CONCAT('delete-local:', {$batch})
                    WHEN type = 'export_stock_admin' AND action = 'deleted'
                        AND model IN ('ExportStockBox', 'ExportStockPallet') AND {$batch} IS NOT NULL
                        THEN CONCAT('delete-export:', {$batch})
                    WHEN type = 'export_receiving_batch' AND action = 'processed' AND model = 'ExportReceivingBatch'
                        AND model_id IS NOT NULL
                        THEN CONCAT('receive-export:', model_id)
                    WHEN receipt.export_receiving_batch_id IS NOT NULL
                        THEN CONCAT('receive-export:', receipt.export_receiving_batch_id)
                    WHEN type = 'export_stock_placement' AND action = 'placed' AND {$reference} IS NOT NULL
                        THEN CONCAT('place-export:', {$reference})
                    WHEN type = 'box_pallet_moved' AND action = 'box_moved_batch' AND {$reference} IS NOT NULL
                        THEN CONCAT('move-box:', {$reference})
                    WHEN type = 'export_customer_stock' AND action IN ('reserved', 'owner_changed', 'released')
                        AND {$reference} IS NOT NULL
                        THEN CONCAT('owner-export:', {$reference})
                    WHEN type IN ('expired_box', 'export_expired_box')
                        AND action IN ('bulk_start', 'bulk_qa', 'bulk_packing', 'bulk_receive')
                        THEN CONCAT('expired:', audit_logs.id)
                    WHEN type IN ('expired_box', 'export_expired_box')
                        AND action IN ('sent_qa', 'qa_passed', 'qa_rejected', 'sent_packing', 'packing_received', 'replacement_created')
                        THEN COALESCE(({$expiredHeader}), CONCAT('record:', audit_logs.id))
                    WHEN model = 'DeliveryPickSession' AND model_id IS NOT NULL
                        AND type IN ('stock_withdrawal', 'delivery_pick') AND action = 'completed'
                        THEN CONCAT('delivery-complete:', model_id)
                    WHEN model = 'DeliveryPickSession' AND model_id IS NOT NULL
                        AND ((type = 'stock_withdrawal' AND action = 'reversed')
                            OR (type = 'delivery_redo' AND action IN ('redo', 'not_full_restored')))
                        THEN CONCAT('delivery-redo:', model_id)
                    ELSE CONCAT('record:', audit_logs.id)
                END AS activity_key
            ")
            ->selectRaw("
                CASE WHEN type = 'export_receiving_batch' OR action IN (
                    'box_deleted_by_stock_view', 'bulk_start', 'bulk_qa', 'bulk_packing', 'bulk_receive', 'redo'
                ) OR (type = 'stock_withdrawal' AND action = 'completed')
                    OR (type = 'export_stock_admin' AND model = 'ExportStockBox')
                    THEN 1 ELSE 0 END AS preferred
            ")
            ->selectRaw("
                CASE WHEN type = 'stock_withdrawal' AND model = 'DeliveryPickSession'
                    THEN COALESCE({$withdrawalBoxCount}, 0)
                    WHEN action = 'box_deleted_by_stock_view'
                    OR (type = 'export_stock_admin' AND action = 'deleted' AND model = 'ExportStockBox')
                    OR (type = 'export_stock_receipt' AND action = 'received')
                    OR (type = 'export_stock_placement' AND action = 'placed')
                    OR (type = 'box_pallet_moved' AND action = 'box_moved_batch')
                    OR (type = 'export_customer_stock' AND action IN ('reserved', 'owner_changed', 'released'))
                    OR (type IN ('expired_box', 'export_expired_box') AND action IN (
                        'sent_qa', 'qa_passed', 'qa_rejected', 'sent_packing', 'packing_received'
                    )) THEN 1 ELSE 0 END AS box_count
            ");
    }

    private function expiredHeader(): string
    {
        $details = $this->jsonValue('audit_logs', 'id');
        $replacement = $this->jsonValue('audit_logs', 'handling_id');
        $handling = "CASE WHEN audit_logs.action = 'replacement_created' THEN {$replacement} ELSE {$details} END";
        $header = $this->validJson('header');
        $contains = DB::getDriverName() === 'sqlite'
            ? "EXISTS (SELECT 1 FROM json_each({$header}, '$.handling_ids') AS member WHERE CAST(member.value AS TEXT) = CAST(({$handling}) AS TEXT))"
            : "JSON_CONTAINS({$header}, ({$handling}), '$.handling_ids') = 1";

        return "
            SELECT CONCAT('expired:', header.id) FROM audit_logs AS header
            WHERE header.type = audit_logs.type AND header.id > audit_logs.id
                AND header.action = CASE audit_logs.action
                    WHEN 'sent_qa' THEN 'bulk_start'
                    WHEN 'qa_passed' THEN 'bulk_qa'
                    WHEN 'qa_rejected' THEN 'bulk_qa'
                    WHEN 'sent_packing' THEN 'bulk_packing'
                    ELSE 'bulk_receive' END
                AND {$contains}
            ORDER BY header.id LIMIT 1
        ";
    }

    private function jsonValue(string $table, string $key): string
    {
        $value = 'JSON_EXTRACT('.$this->validJson($table).", '$.{$key}')";
        if (DB::getDriverName() !== 'sqlite') {
            $value = "JSON_UNQUOTE({$value})";
        }

        return "NULLIF(NULLIF({$value}, ''), 'null')";
    }

    private function validJson(string $table): string
    {
        return "CASE WHEN JSON_VALID({$table}.new_values) THEN {$table}.new_values END";
    }
}
