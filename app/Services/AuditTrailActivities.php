<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AuditTrailActivities
{
    public function __construct(private readonly AuditTrailSearch $search) {}

    public function paginate(array $filters, int $limit = 50): LengthAwarePaginator
    {
        $page = $this->matchingActivities($filters)
            ->selectRaw('COALESCE(MAX(CASE WHEN preferred THEN id END), MAX(id)) AS representative_id')
            ->selectRaw('MAX(created_at) AS activity_at')
            ->selectRaw('COUNT(*) AS member_count')
            ->selectRaw('SUM(box_count) AS box_count')
            ->orderByDesc('activity_at')->orderByDesc('representative_id')->paginate($limit);

        $logs = AuditLog::with('user')->whereKey($page->getCollection()->pluck('representative_id')->all())
            ->get()->keyBy('id');

        return $page->through(function ($activity) use ($logs) {
            $log = $logs[$activity->representative_id];
            $log->activity_key = $activity->activity_key;
            $log->activity_box_count = (int) $activity->box_count;
            $log->activity_member_count = (int) $activity->member_count;

            return $log;
        });
    }

    /** Export all audit records that belong to the activities found by a search. */
    public function searchExport(array $filters): EloquentBuilder
    {
        $activities = $this->matchingActivities($filters);
        $ids = DB::query()->fromSub($this->entries(), 'entries')
            ->whereIn('activity_key', $activities)->select('id');

        return AuditLog::query()->whereIn('id', $ids);
    }

    private function matchingActivities(array $filters): Builder
    {
        $entries = $this->entries();
        $term = $filters['q'] ?? '';
        if ($term !== '') {
            $this->search->addMatchColumn($entries, $term);
        }
        $activities = DB::query()->fromSub($entries, 'entries')->groupBy('activity_key')->select('activity_key');
        [$conditions, $bindings] = $this->filter($filters);
        if ($conditions !== '') {
            $activities->havingRaw("MAX(CASE WHEN {$conditions} THEN 1 ELSE 0 END) = 1", $bindings);
        }
        if ($term !== '') {
            $activities->havingRaw('MAX(matches_search) = 1');
        }

        return $activities;
    }

    public function summary(array $dates): array
    {
        $activities = DB::query()->fromSub($this->entries(), 'entries');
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
        $summary = DB::query()->fromSub($activities, 'activities')->selectRaw('COUNT(*) AS total_actions');
        foreach (array_keys($metrics) as $metric) {
            $summary->selectRaw("COALESCE(SUM({$metric}), 0) AS {$metric}");
        }

        return array_map('intval', (array) $summary->first());
    }

    /** @return Collection<int, AuditLog> */
    public function members(AuditLog $log): Collection
    {
        $key = $this->entries()->where('audit_logs.id', $log->id)->first()->activity_key;
        $log->activity_key = $key;
        $ids = DB::query()->fromSub($this->entries(), 'entries')
            ->where('activity_key', $key)->select('id');

        $members = AuditLog::with('user')->whereIn('id', $ids)->orderBy('id')->get();
        $log->activity_member_count = $members->count();

        return $members;
    }

    private function filter(array $filters): array
    {
        $conditions = $bindings = [];
        foreach (['type', 'action', 'user_id'] as $column) {
            if (! empty($filters[$column])) {
                $conditions[] = $column.' = ?';
                $bindings[] = $filters[$column];
            }
        }
        if (! empty($filters['start_date'])) {
            $conditions[] = 'created_at >= ?';
            $bindings[] = $filters['start_date'].' 00:00:00';
        }
        if (! empty($filters['end_date'])) {
            $conditions[] = 'created_at <= ?';
            $bindings[] = $filters['end_date'].' 23:59:59';
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    private function entries(): Builder
    {
        $log = 'audit_logs';
        $batch = $this->jsonValue($log, 'batch_reference');
        $reference = $this->jsonValue($log, 'activity_reference');
        $withdrawalBoxCount = $this->jsonValue($log, 'total_box_quantity');
        $expiredHeader = $this->expiredHeader();

        // Join through the received stock ID, which is unique over all receiving batch items.
        return DB::table($log)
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
