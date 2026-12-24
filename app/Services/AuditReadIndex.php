<?php

namespace App\Services;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AuditReadIndex
{
    public function __construct(private readonly AuditTrailActivities $source, private readonly AuditTrailSearch $search) {}

    public function available(): bool
    {
        return config('app.audit_read_index', true) && Schema::hasTable('audit_read_state');
    }

    public function repairRecentChanges(): void
    {
        if (! $this->available() || ! DB::table('audit_read_state')->where('phase', 'ready')->exists()
            || ! DB::table('audit_read_dirty')->exists()) {
            return;
        }

        try {
            app(AuditReadIndexer::class)->refresh(50, inline: true);
        } catch (QueryException | \OverflowException $exception) {
            // A failed repair leaves the journal intact, so the source remains authoritative.
            report($exception);
        }
    }

    public function paginate(array $filters, int $limit, bool $allowTrigram = true): ?Paginator
    {
        $state = $this->readyState();
        if ($state === null) {
            return null;
        }

        $number = Paginator::resolveCurrentPage();
        $term = $filters['q'] ?? '';
        [$conditions, $bindings] = $this->source->filter($filters, 'audit_logs.');
        if ($term === '' && $conditions === '') {
            return $this->pageByDay($number, $limit);
        }

        $activities = DB::table('audit_read_activities as activity')->select('activity.*');
        if ($term !== '') {
            $hits = $this->search->matchingKeys($term, $state, $allowTrigram);
            $activities->joinSub($hits, 'search_keys', 'search_keys.activity_key', '=', 'activity.activity_key');
        }
        if ($conditions !== '') {
            if ($term === '') {
                $keys = DB::table('audit_logs')->whereRaw($conditions, $bindings)
                    ->join('audit_read_members as member', 'member.audit_id', '=', 'audit_logs.id')->select('member.activity_key')->distinct();
                $activities->joinSub($keys, 'filter_keys', 'filter_keys.activity_key', '=', 'activity.activity_key');
            } else {
                // A search can match one member while the explicit filters match another member.
                $activities->whereExists(DB::table('audit_read_members as member')->join('audit_logs', 'audit_logs.id', '=', 'member.audit_id')
                    ->whereColumn('member.activity_key', 'activity.activity_key')->whereRaw($conditions, $bindings)->selectRaw('1'));
            }
        }

        try {
            return $this->pageOfMatches($activities, $number, $limit);
        } catch (QueryException $exception) {
            if ($allowTrigram && $term !== '' && $state->trigram && str_contains($exception->getMessage(), 'FTS query exceeds result cache limit')) {
                return $this->paginate($filters, $limit, allowTrigram: false);
            }

            throw $exception;
        }
    }

    public function keyFor(int $auditId): ?string
    {
        return $this->readyState() === null ? null : DB::table('audit_read_members')->where('audit_id', $auditId)->value('activity_key');
    }

    private function readyState(): ?object
    {
        return $this->available() ? DB::table('audit_read_state')->where('phase', 'ready')
            ->whereNotExists(DB::table('audit_read_dirty')->selectRaw('1'))->first() : null;
    }

    private function pageByDay(int $number, int $limit): Paginator
    {
        $days = DB::table('audit_read_days')->orderByDesc('day')->get();
        $total = (int) $days->sum('activity_count');
        $rows = collect();
        if ($number <= (int) ceil($total / $limit)) {
            $offset = ($number - 1) * $limit;
            foreach ($days as $day) {
                $count = (int) $day->activity_count;
                if ($offset >= $count) {
                    $offset -= $count;
                    continue;
                }
                $size = min($limit - $rows->count(), $count - $offset);
                $query = DB::table('audit_read_activities')->where('day', $day->day)->limit($size);
                $reverseOffset = $count - ($offset + $size);
                if ($reverseOffset < $offset) {
                    $batch = $query->orderBy('activity_at')->orderBy('representative_id')->offset($reverseOffset)->get()->reverse();
                } else {
                    $batch = $query->orderByDesc('activity_at')->orderByDesc('representative_id')->offset($offset)->get();
                }
                $rows = $batch->values();
                if ($size < $limit) {
                    $rows = $rows->concat(DB::table('audit_read_activities')->where('day', '<', $day->day)
                        ->orderByDesc('day')->orderByDesc('activity_at')->orderByDesc('representative_id')->limit($limit - $size)->get());
                }
                break;
            }
        }

        return new Paginator($rows, $total, $limit, $number, ['path' => Paginator::resolveCurrentPath()]);
    }

    private function pageOfMatches(Builder $activities, int $page, int $limit): Paginator
    {
        $connection = $activities->getConnection();
        $order = (clone $activities)->orderByDesc('activity.activity_at')->orderByDesc('activity.representative_id');
        if ($connection instanceof MySqlConnection
            && version_compare($connection->getServerVersion(), $connection->isMaria() ? '10.2' : '8.0.2', '<')) {
            return $order->paginate($limit);
        }
        $rows = $order->selectRaw('COUNT(*) OVER () AS matched_total')->forPage($page, $limit)->get();
        $total = $rows->first()?->matched_total ?? ($page === 1 ? 0 : $activities->count());

        return new Paginator($rows, (int) $total, $limit, $page, ['path' => Paginator::resolveCurrentPath()]);
    }
}
