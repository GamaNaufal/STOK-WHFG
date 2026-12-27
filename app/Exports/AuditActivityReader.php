<?php

namespace App\Exports;

use App\Models\AuditLog;
use App\Services\AuditTrailActivities;
use Generator;
use Illuminate\Support\Collection;
use RuntimeException;
use SplTempFileObject;

/** Batch reads keep the XLSX snapshot consistent without holding the full audit history in RAM. */
final class AuditActivityReader
{
    public function __construct(private readonly AuditTrailActivities $activities) {}

    public function read(array $filters): Generator
    {
        // Drain the unbuffered MySQL cursor before looking up the snapshots on this connection.
        $spool = new SplTempFileObject(512 * 1024);
        foreach (ReportCursor::rows($this->activities->exportMembership($filters)) as $row) {
            $line = json_encode($row, JSON_THROW_ON_ERROR)."\n";
            if ($spool->fwrite($line) !== strlen($line)) {
                throw new RuntimeException('Cannot stage audit activity IDs.');
            }
        }
        $spool->rewind();
        $batch = [];
        $previous = null;
        while (! $spool->eof()) {
            $line = $spool->fgets();
            if ($line === '') {
                break;
            }
            $row = json_decode($line, false, 512, JSON_THROW_ON_ERROR);
            if (count($batch) >= 300 && $previous !== $row->representative_id) {
                yield from $this->hydrate($batch);
                $batch = [];
            }
            $batch[] = $row;
            $previous = $row->representative_id;
        }
        if ($batch) {
            yield from $this->hydrate($batch);
        }
    }

    private function hydrate(array $batch): Generator
    {
        $logs = AuditLog::with('user:id,name')->whereIntegerInRaw('id', array_column($batch, 'id'))
            ->get(['id', 'model', 'model_id', 'type', 'action', 'user_id', 'description', 'created_at', 'old_values', 'new_values'])
            ->keyBy('id');
        $sessions = $exportBoxes = [];
        foreach ($logs as $entry) {
            if ($entry->action !== 'completed') {
                continue;
            }
            if ($entry->type === 'stock_withdrawal' && $entry->model === 'DeliveryPickSession' && $entry->model_id) {
                $sessions[] = $entry->model_id;
            }
            if ($entry->type === 'export_fulfillment') {
                foreach ((array) ($entry->getOldValuesArray()['boxes'] ?? []) as $box) {
                    if (isset($box['commitment_id'], $box['box_id']) && is_numeric($box['box_id'])) {
                        $exportBoxes[] = (int) $box['box_id'];
                    }
                }
            }
        }

        // A start or reservation can precede the requested dates. It is supporting evidence only.
        $starts = $this->evidence('delivery_pick', 'started', 'DeliveryPickSession', $sessions);
        $reservations = $this->evidence('export_stock_reservation', 'reserved', 'ExportStockBox', $exportBoxes);

        foreach (collect($batch)->groupBy('representative_id') as $id => $group) {
            $members = $group->map(function ($row) use ($logs) {
                $entry = $logs[$row->id];
                $entry->activity_key = $row->activity_key;
                $entry->in_filter = (bool) $row->in_filter;
                $entry->matches_search = (bool) $row->matches_search;

                return $entry;
            });
            $log = $logs[$id];
            $log->activity_member_count = $members->count();
            $subject = $members->firstWhere('type', 'stock_withdrawal') ?? $log;
            $start = $subject->model === 'DeliveryPickSession'
                ? $starts->get($subject->model_id)?->first(fn ($item) => $item->id < $subject->id)
                : null;

            yield [$log, $members, $subject, $start, $reservations];
        }
    }

    private function evidence(string $type, string $action, string $model, array $ids): Collection
    {
        if (! $ids) {
            return collect();
        }

        return AuditLog::where(compact('type', 'action', 'model'))->whereIntegerInRaw('model_id', array_unique($ids))
            ->orderByDesc('id')->get(['id', 'model_id', 'new_values'])->groupBy('model_id');
    }
}
