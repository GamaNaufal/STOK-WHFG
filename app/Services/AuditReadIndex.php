<?php

namespace App\Services;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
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

        try {
            return $this->filteredPage($state, $term, $conditions, $bindings, $number, $limit, $allowTrigram);
        } catch (QueryException $exception) {
            if ($allowTrigram && $term !== '' && $state->trigram && str_contains($exception->getMessage(), 'FTS query exceeds result cache limit')) {
                return $this->paginate($filters, $limit, allowTrigram: false);
            }

            throw $exception;
        }
    }

    private function filteredPage(object $state, string $term, string $conditions, array $bindings, int $number, int $limit, bool $allowTrigram): Paginator
    {
        $activities = DB::table('audit_read_activities as activity')->select('activity.*');
        if ($term !== '') {
            $hits = $this->search->matchingKeys($term, $state, $allowTrigram);
            $atoms = ($state->search_atoms ?? false) ? $this->search->matchingAtoms($term, $state, $allowTrigram) : collect();
            if ($atoms->isNotEmpty()) {
                $postings = DB::table('audit_read_search_atom_activities as posting')->whereIntegerInRaw('posting.atom_id', $atoms->pluck('id'));
                if ($conditions === '' && ! (clone $hits)->exists()) {
                    return $this->pageOfAtoms($postings, $atoms, $number, $limit);
                }
                $hits->union($postings->join('audit_read_activities as matched', 'matched.representative_id', '=', 'posting.representative_id')->select('matched.activity_key'));
            }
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

        return $this->pageOfMatches($activities, $number, $limit);
    }

    private function pageOfAtoms(Builder $postings, Collection $atoms, int $page, int $limit): Paginator
    {
        if ($atoms->count() === 1) {
            $total = (int) $atoms->first()->activity_count;
            $ids = $page <= (int) ceil($total / $limit) ? $postings->orderByDesc('activity_at')
                ->orderByDesc('representative_id')->forPage($page, $limit)->pluck('representative_id') : collect();

            return $this->hydratePage($ids, $total, $limit, $page);
        }

        if ($page <= intdiv(10000, $atoms->count() * $limit)) {
            $count = (clone $postings)->distinct();
            if ($count->getConnection() instanceof MySqlConnection) {
                // Count within the selected atom ranges instead of scanning the representative ID index.
                $count->forceIndex('PRIMARY');
            }
            $total = $count->count('representative_id');
            if ($page > (int) ceil($total / $limit)) {
                return $this->hydratePage(collect(), $total, $limit, $page);
            }

            // Every activity on the requested page is in the first page × limit rows of at least one posting list.
            $leading = null;
            foreach ($atoms as $atom) {
                $slice = (clone $postings)->where('posting.atom_id', $atom->id)->select('representative_id', 'activity_at')
                    ->orderByDesc('activity_at')->orderByDesc('representative_id')->limit($page * $limit);
                $branch = DB::query()->fromSub($slice, 'atom_slice')->select('representative_id', 'activity_at');
                $leading = $leading === null ? $branch : $leading->unionAll($branch);
            }
            $ids = DB::query()->fromSub($leading, 'leading')->distinct()->orderByDesc('activity_at')
                ->orderByDesc('representative_id')->forPage($page, $limit)->get(['representative_id', 'activity_at'])->pluck('representative_id');

            return $this->hydratePage($ids, $total, $limit, $page);
        }

        $unique = $postings->select('representative_id', 'activity_at')->distinct();

        return $this->pageOfMatches(DB::query()->fromSub($unique, 'activity'), $page, $limit);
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
        $ids = $order->select('activity.representative_id')->selectRaw('COUNT(*) OVER () AS matched_total')->forPage($page, $limit)->get();
        $total = $ids->first()?->matched_total ?? ($page === 1 ? 0 : $activities->count());

        return $this->hydratePage($ids->pluck('representative_id'), (int) $total, $limit, $page);
    }

    private function hydratePage(Collection $ids, int $total, int $limit, int $page): Paginator
    {
        $rows = collect();
        if ($ids->isNotEmpty()) {
            $selected = DB::table('audit_read_activities')->whereIntegerInRaw('representative_id', $ids)
                ->get()->keyBy('representative_id');
            $rows = $ids->map(fn ($id) => $selected[$id]);
        }

        return new Paginator($rows, $total, $limit, $page, ['path' => Paginator::resolveCurrentPath()]);
    }
}
