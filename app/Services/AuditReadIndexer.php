<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Maintains derived data. Audit writes only add to the database change journal. */
final class AuditReadIndexer
{
    private const MEMBER_COLUMNS = ['audit_id', 'activity_key', 'activity_at', 'preferred', 'box_count', 'expiry_header_type', 'search_text', 'search_description'];
    private const MAX_COMPACT_SNAPSHOT_BYTES = 131072;

    public function __construct(
        private readonly AuditTrailActivities $source,
        private readonly AuditTrailSearch $search,
        private readonly AuditReadSearchAtoms $atoms,
    ) {}

    public function begin(bool $restart = false): void
    {
        $this->write(function () use ($restart) {
            $state = $this->lock();
            if (in_array($state->phase, ['building', 'ready'], true) && ! $restart) {
                return;
            }
            foreach (['audit_read_activities', 'audit_read_days', 'audit_read_members', 'audit_read_dirty'] as $table) {
                DB::table($table)->delete();
            }
            if ($state->references_index ?? false) {
                DB::table('audit_read_references')->delete();
            }
            if ($state->trigram) {
                DB::table($this->trigramTable(false))->delete();
            }
            $values = [
                'phase' => 'building', 'processed_id' => 0, 'build_end' => DB::table('audit_logs')->max('id') ?? 0,
            ];
            if (Schema::hasColumn('audit_read_state', 'compact_search')) {
                $values['compact_search'] = (bool) $state->trigram;
                if ($state->trigram && DB::getDriverName() === 'sqlite') {
                    DB::table('audit_read_search_fts')->delete();
                }
            }
            if (Schema::hasColumn('audit_read_state', 'search_atoms')) {
                $this->atoms->clear();
                $values['search_atoms'] = $values['compact_search'] ?? false;
            }
            DB::table('audit_read_state')->where('id', 1)->update($values);
        });
    }

    /** Returns the number of source rows still to traverse in the initial build, measured by ID. */
    public function buildBatch(int $size): int
    {
        return $this->write(function () use ($size) {
            $state = $this->lock();
            if ($state->phase !== 'building') {
                return 0;
            }

            $last = DB::table('audit_logs')->where('id', '>', $state->processed_id)->where('id', '<=', $state->build_end)
                ->orderBy('id')->limit($size)->pluck('id')->last();
            if ($last === null) {
                $this->insertActivities();
                if ($state->search_atoms ?? false) {
                    $this->atoms->replaceActivities();
                }
                DB::table('audit_read_days')->insertUsing(['day', 'activity_count'], DB::table('audit_read_activities')
                    ->select('day')->selectRaw('COUNT(*)')->groupBy('day'));
                DB::table('audit_read_state')->where('id', 1)->update(['phase' => 'ready']);

                return 0;
            }

            $entries = $this->source->indexEntries()->where('audit_logs.id', '>', $state->processed_id)->where('audit_logs.id', '<=', $last);
            if (($state->search_atoms ?? false) && (int) $state->processed_id === 0) {
                $this->atoms->seed(clone $entries);
            }
            $this->insertMembers($entries, $state);
            if ($state->references_index ?? false) {
                $this->insertReferences(DB::table('audit_logs')->where('id', '>', $state->processed_id)->where('id', '<=', $last));
            }
            if ($state->trigram && DB::getDriverName() === 'sqlite') {
                $this->insertTrigrams(DB::table('audit_read_members')->where('audit_id', '>', $state->processed_id)->where('audit_id', '<=', $last),
                    $state);
            }
            DB::table('audit_read_state')->where('id', 1)->update(['processed_id' => $last]);

            return max(1, (int) $state->build_end - (int) $last);
        });
    }

    public function refresh(int $size, bool $inline = false): int
    {
        return $this->write(function () use ($size, $inline) {
            $state = $this->lock();
            if ($state->phase !== 'ready') {
                return 0;
            }

            $changes = DB::table('audit_read_dirty')->orderBy('kind')->orderBy('source_id')->limit($size + (int) $inline)->lockForUpdate()->get();
            if ($changes->isEmpty() || ($inline && $changes->count() > $size)) {
                return 0;
            }
            $ids = $changes->where('kind', 'l')->pluck('source_id');
            $receiptIds = $changes->where('kind', 'r')->pluck('source_id');
            if ($receiptIds->isNotEmpty()) {
                $ids = $ids->merge(DB::table('audit_logs')->where('type', 'export_stock_receipt')
                    ->whereIn('model_id', $receiptIds)->pluck('id'));
            }
            $ids = $ids->unique()->values();
            $expiry = DB::table('audit_read_members')->whereIn('audit_id', $ids)->whereNotNull('expiry_header_type')->distinct()->pluck('expiry_header_type')
                ->merge(DB::table('audit_logs')->whereIn('id', $ids)->whereIn('type', ['expired_box', 'export_expired_box'])
                    ->whereIn('action', ['bulk_start', 'bulk_qa', 'bulk_packing', 'bulk_receive'])->distinct()->pluck('type'))->unique();
            if ($inline && ($expiry->isNotEmpty() || $ids->count() > $size)) {
                return 0;
            }

            foreach ($ids->chunk(500) as $batch) {
                $this->replaceMembers($batch->all(), $state);
            }
            // Appending or editing a bulk header can attach an earlier orphan to a group.
            if ($expiry->isNotEmpty()) {
                DB::table('audit_logs')->whereIn('type', $expiry)->select('id')->chunkById(500, function ($rows) use ($state) {
                    $this->replaceMembers($rows->pluck('id')->all(), $state);
                });
            }
            foreach ($changes->groupBy('kind') as $kind => $rows) {
                DB::table('audit_read_dirty')->where('kind', $kind)->whereIn('source_id', $rows->pluck('source_id'))->delete();
            }

            return $changes->count();
        }, $inline);
    }

    private function replaceMembers(array $ids, object $state): void
    {
        $trigram = (bool) $state->trigram;
        $members = DB::table('audit_read_members')->whereIn('audit_id', $ids);
        $keys = (clone $members)->distinct()->pluck('activity_key');
        $members->delete();
        if ($state->search_atoms ?? false) {
            DB::table('audit_read_search_member_atoms')->whereIntegerInRaw('audit_id', $ids)->delete();
        }
        if ($trigram) {
            DB::table($this->trigramTable((bool) ($state->compact_search ?? false)))
                ->whereIn(DB::getDriverName() === 'sqlite' ? 'rowid' : 'audit_id', $ids)->delete();
        }
        $this->insertMembers($this->source->indexEntries()->whereIn('audit_logs.id', $ids), $state);
        if ($state->references_index ?? false) {
            DB::table('audit_read_references')->whereIn('audit_id', $ids)->delete();
            $this->insertReferences(DB::table('audit_logs')->whereIn('id', $ids));
        }
        if ($trigram && DB::getDriverName() === 'sqlite') {
            $this->insertTrigrams(clone $members, $state);
        }
        $keys = $keys->merge((clone $members)->distinct()->pluck('activity_key'))->unique();
        if ($keys->isEmpty()) {
            return;
        }

        $activities = DB::table('audit_read_activities')->whereIn('activity_key', $keys);
        $oldDays = $this->totalsByDay(clone $activities);
        $oldRepresentatives = ($state->search_atoms ?? false) ? (clone $activities)->pluck('representative_id')->all() : [];
        $activities->delete();
        $this->insertActivities($keys->all());
        if ($state->search_atoms ?? false) {
            $this->atoms->replaceActivities($keys->all(), $oldRepresentatives);
        }
        $newDays = $this->totalsByDay($activities);
        foreach ($oldDays->keys()->merge($newDays->keys())->unique() as $day) {
            $delta = (int) $newDays->get($day) - (int) $oldDays->get($day);
            $query = DB::table('audit_read_days')->where('day', $day);
            if ($delta > 0 && ! $query->increment('activity_count', $delta)) {
                DB::table('audit_read_days')->insert(['day' => $day, 'activity_count' => $delta]);
            } elseif ($delta < 0) {
                $query->decrement('activity_count', -$delta);
                $query->where('activity_count', 0)->delete();
            }
        }
    }

    private function totalsByDay(Builder $activities)
    {
        return $activities->groupBy('day')->select('day')->selectRaw('COUNT(*) AS amount')->pluck('amount', 'day');
    }

    private function insertMembers(Builder $entries, object $state): void
    {
        $query = DB::query()->fromSub($entries, 'audit_entries')->selectRaw('id AS audit_id, activity_key, created_at AS activity_at,
            preferred, box_count, CASE WHEN type IN (\'expired_box\', \'export_expired_box\')
            AND action IN (\'bulk_start\', \'bulk_qa\', \'bulk_packing\', \'bulk_receive\') THEN type END AS expiry_header_type');
        if (DB::getDriverName() === 'sqlite') {
            DB::table('audit_read_members')->insertUsing(self::MEMBER_COLUMNS, $query->addSelect('search_text')->selectRaw('NULL AS search_description'));

            return;
        }

        $trigram = (bool) $state->trigram;
        $compact = (bool) ($state->compact_search ?? false);
        $dictionary = ($state->search_atoms ?? false) ? $this->atoms->dictionary(false) : [];
        $canIndexText = $trigram && AuditTrailSearch::mysqlTrigramSupported();
        // Limit transfer as well as inserts. Batches of historical snapshots can be large.
        $query->addSelect('description')->selectRaw('CASE WHEN OCTET_LENGTH(old_values) <= ? THEN old_values END AS old_values,
            CASE WHEN OCTET_LENGTH(new_values) <= ? THEN new_values END AS new_values,
            (COALESCE(OCTET_LENGTH(old_values), 0) > ? OR COALESCE(OCTET_LENGTH(new_values), 0) > ?) AS large_snapshot',
            array_fill(0, 4, self::MAX_COMPACT_SNAPSHOT_BYTES))
            ->chunkById(500, function ($entries) use ($trigram, $compact, $canIndexText, $dictionary) {
            $batch = $entries->map(function ($entry) {
                if (mb_strlen($entry->activity_key) > 191) {
                    throw new \OverflowException('An audit activity reference exceeds the indexable length. Source queries remain available.');
                }
                $row = (array) $entry;
                $row['search_text'] = $entry->large_snapshot ? null : $this->search->mysqlIndexText($entry->old_values, $entry->new_values);
                $row['search_description'] = $entry->description;
                $row['search_legacy'] = $row['search_text'] === null;
                unset($row['old_values'], $row['new_values'], $row['description'], $row['large_snapshot']);

                return $row;
            });
            DB::table('audit_read_members')->insert($batch->all());
            if ($trigram) {
                $memberAtoms = [];
                $grams = $batch->map(function (array $member) use ($canIndexText, $compact, $dictionary, &$memberAtoms) {
                    [$text, $atomIds] = $this->atoms->split($member['search_text'], false, $dictionary);
                    $terms = $canIndexText ? $this->search->mysqlGrams($text, $member['search_description']) : null;
                    $row = ['audit_id' => $member['audit_id'], 'indexed' => $terms !== null, 'terms' => $terms];
                    if ($compact) {
                        $row['activity_key'] = $member['activity_key'];
                        $row['search_text'] = $terms !== null ? $text : null;
                        $row['search_description'] = $terms !== null ? $member['search_description'] : null;
                    }
                    if ($terms !== null && $atomIds !== []) {
                        $memberAtoms[] = ['audit_id' => $member['audit_id'], 'atom_ids' => json_encode($atomIds, JSON_THROW_ON_ERROR)];
                    }

                    return $row;
                });
                DB::table('audit_read_mysql_grams')->insert($grams->all());
                if ($memberAtoms !== []) {
                    DB::table('audit_read_search_member_atoms')->insert($memberAtoms);
                }
            }
        }, 'audit_entries.id', 'audit_id');
    }

    private function trigramTable(bool $compact): string
    {
        if (DB::getDriverName() !== 'sqlite') {
            return 'audit_read_mysql_grams';
        }

        return $compact ? 'audit_read_search_fts' : 'audit_read_trigrams';
    }

    private function insertTrigrams(Builder $members, object $state): void
    {
        $compact = (bool) ($state->compact_search ?? false);
        $dictionary = ($state->search_atoms ?? false) ? $this->atoms->dictionary(true) : [];
        if ($dictionary !== []) {
            $members->select('audit_id', 'activity_key')->selectRaw('LOWER(search_text) AS search_text')->chunkById(500, function ($entries) use ($dictionary) {
                $rows = $memberAtoms = [];
                foreach ($entries as $entry) {
                    [$text, $atomIds] = $this->atoms->split($entry->search_text, true, $dictionary);
                    $rows[] = ['rowid' => $entry->audit_id, 'search_text' => $text, 'activity_key' => $entry->activity_key];
                    if ($atomIds !== []) {
                        $memberAtoms[] = ['audit_id' => $entry->audit_id, 'atom_ids' => json_encode($atomIds, JSON_THROW_ON_ERROR)];
                    }
                }
                DB::table('audit_read_search_fts')->insert($rows);
                if ($memberAtoms !== []) {
                    DB::table('audit_read_search_member_atoms')->insert($memberAtoms);
                }
            }, 'audit_id');

            return;
        }
        $target = ['rowid', 'search_text'];
        $members->select('audit_id')->selectRaw($compact ? 'LOWER(search_text)' : 'search_text');
        if ($compact || ($state->fts_keys ?? false)) {
            $target[] = 'activity_key';
            $members->addSelect('activity_key');
        }
        DB::table($this->trigramTable($compact))->insertUsing($target, $members);
    }

    private function insertReferences(Builder $logs): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $references = (clone $logs)->where('model', 'DeliveryOrder')->whereNotNull('model_id')
            ->selectRaw("id AS audit_id, 0 AS slot, CONCAT('', model_id) AS reference");
        foreach (['old_values', 'new_values'] as $slot => $column) {
            $value = $this->search->deliveryValue($column, $sqlite);
            $source = (clone $logs)->selectRaw('id AS audit_id, '.($slot + 1)." AS slot, {$value} AS reference");
            $references->unionAll(DB::query()->fromSub($source, 'delivery_ref')->whereNotNull('reference'));
        }
        DB::table('audit_read_references')->insertUsing(['audit_id', 'slot', 'reference'], $references);
    }

    private function insertActivities(?array $keys = null): void
    {
        $rollup = DB::table('audit_read_members')->when($keys !== null, fn ($query) => $query->whereIn('activity_key', $keys))
            ->groupBy('activity_key')->select('activity_key')
            ->selectRaw("COALESCE(MAX(CASE WHEN preferred THEN audit_id END), MAX(audit_id)), MAX(activity_at),
                COALESCE(SUBSTR(MAX(activity_at), 1, 10), ''), COUNT(*), SUM(box_count)");
        DB::table('audit_read_activities')->insertUsing(['activity_key', 'representative_id', 'activity_at', 'day', 'member_count', 'box_count'], $rollup);
    }

    private function lock(): object
    {
        // A write also reserves the SQLite writer before the first consistent read.
        DB::table('audit_read_state')->where('id', 1)->update(['id' => 1]);

        return DB::table('audit_read_state')->where('id', 1)->lockForUpdate()->first()
            ?? throw new RuntimeException('Audit read index has no state row.');
    }

    private function write(Closure $callback, bool $inline = false): mixed
    {
        if (DB::getDriverName() === 'sqlite') {
            if (! $inline) {
                return DB::transaction($callback, 3);
            }
            $timeout = (int) DB::scalar('PRAGMA busy_timeout');
            DB::statement('PRAGMA busy_timeout = 25');
            try {
                return DB::transaction($callback);
            } finally {
                DB::statement('PRAGMA busy_timeout = '.$timeout);
            }
        }

        $name = 'whfg.audit.read.'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 40);
        if ((int) DB::scalar('SELECT GET_LOCK(?, ?)', [$name, $inline ? 0 : 5], false) !== 1) {
            return 0;
        }
        try {
            return DB::transaction($callback, 3);
        } finally {
            DB::scalar('SELECT RELEASE_LOCK(?)', [$name], false);
        }
    }
}
