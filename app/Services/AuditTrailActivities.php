<?php

namespace App\Services;

use App\Models\AuditLog;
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

        $boxCount = $this->jsonValue('audit_logs', 'total_box_quantity');
        $fallback = $this->jsonValue('audit_logs', 'box_count');
        $logs = AuditLog::with('user:id,name')->whereKey($page->getCollection()->pluck('representative_id')->all())
            ->select(['id', 'created_at', 'type', 'action', 'model', 'user_id', 'description'])
            ->selectRaw("COALESCE({$boxCount}, {$fallback}, 0) AS snapshot_box_count")
            ->when($zeroUngroupedBoxes, fn ($query) => $query->selectRaw('('.self::GROUP_CANDIDATE.') AS group_candidate'))
            ->get()->keyBy('id');

        return $page->through(function ($activity) use ($logs, $zeroUngroupedBoxes) {
            $log = $logs[$activity->representative_id];
            $log->activity_key = $activity->activity_key;
            $log->activity_box_count = $zeroUngroupedBoxes && ! $log->group_candidate ? 0 : (int) $activity->box_count;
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
        $activities = $this->matchingActivities($filters);
        $ids = DB::query()->fromSub($this->entries(), 'entries')
            ->whereIn('activity_key', $activities)->select('id');

        return AuditLog::query()->whereIn('id', $ids);
    }

    public function exportQuery(array $filters): EloquentBuilder
    {
        if (($filters['q'] ?? '') !== '') {
            return $this->searchExport($filters);
        }

        // Exports without a keyword retain the selection of individual audit records.
        $query = AuditLog::query();
        [$conditions, $bindings] = $this->filter($filters);
        if ($conditions !== '') {
            $query->whereRaw($conditions, $bindings);
        }

        return $query;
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

    public function summary(array $dates): array
    {
        $activities = DB::query()->fromSub($this->entries(true), 'entries');
        [$conditions, $bindings] = $this->filter($dates);
        if ($conditions !== '') {
            $activities->whereRaw($conditions, $bindings);
        }
        $activities->groupBy('activity_key')->select('activity_key');

        $metrics = [
            'stock_inputs' => 'stock_input',
            'stock_withdrawals' => 'stock_withdrawal',
            'delivery_redos' => 'delivery_redo',
        ];
        foreach ($metrics as $metric => $type) {
            $activities->selectRaw("MAX(CASE WHEN type = ? THEN 1 ELSE 0 END) AS {$metric}", [$type]);
        }
        $singles = $this->singleRecords($dates)->selectRaw('COUNT(*) AS total_actions');
        $summary = DB::query()->fromSub($activities, 'activities')->selectRaw('COUNT(*) AS total_actions');
        foreach ($metrics as $metric => $type) {
            $summary->selectRaw("COALESCE(SUM({$metric}), 0) AS {$metric}");
            $singles->selectRaw("COALESCE(SUM(CASE WHEN type = ? THEN 1 ELSE 0 END), 0) AS {$metric}", [$type]);
        }

        $totals = DB::query()->fromSub($summary->unionAll($singles), 'counts');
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
        $conditions = $bindings = [];
        foreach (['type', 'action', 'user_id'] as $column) {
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
            ->select(['audit_logs.id', 'audit_logs.created_at', 'audit_logs.type', 'audit_logs.action', 'audit_logs.user_id'])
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
