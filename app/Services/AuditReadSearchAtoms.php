<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Stores the activity membership of repeated search values. Other values stay in the text index. */
final class AuditReadSearchAtoms
{
    public function __construct(private readonly AuditTrailSearch $search) {}

    public function clear(): void
    {
        DB::table('audit_read_search_atom_activities')->delete();
        DB::table('audit_read_search_member_atoms')->delete();
        DB::table('audit_read_search_atoms')->delete();
    }

    public function seed(Builder $entries): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $sample = DB::query()->fromSub($entries, 'audit_entries')->orderBy('id')->limit(2500);
        if ($sqlite) {
            $sample->selectRaw('CASE WHEN LENGTH(search_text) <= 8192 THEN search_text END AS search_text');
        } else {
            $sample->selectRaw('CASE WHEN OCTET_LENGTH(old_values) <= 8192 THEN old_values END AS old_values,
                CASE WHEN OCTET_LENGTH(new_values) <= 8192 THEN new_values END AS new_values');
        }

        $frequency = [];
        foreach ($sample->cursor() as $entry) {
            $text = $sqlite ? $entry->search_text : $this->search->mysqlIndexText($entry->old_values, $entry->new_values);
            foreach (array_unique($this->values($text, $sqlite)) as $value) {
                if (preg_match('/^[\x20-\x7e]{3,128}$/D', $value)) {
                    $key = 'v:'.$value;
                    $frequency[$key] = ($frequency[$key] ?? 0) + 1;
                }
            }
        }
        arsort($frequency);
        $frequent = array_slice(array_keys(array_filter($frequency, fn ($count) => $count >= 4)), 0, 256);
        if ($frequent !== []) {
            DB::table('audit_read_search_atoms')->insert(array_map(function ($key) use ($sqlite) {
                $value = substr($key, 2);

                return ['value' => $sqlite ? $value : json_encode([$value], JSON_THROW_ON_ERROR)];
            }, $frequent));
        }
    }

    public function dictionary(bool $sqlite): array
    {
        $dictionary = [];
        foreach (DB::table('audit_read_search_atoms')->get(['id', 'value']) as $atom) {
            $value = $sqlite ? $atom->value : json_decode($atom->value, true, flags: JSON_THROW_ON_ERROR)[0];
            $dictionary['v:'.$value] = (int) $atom->id;
        }

        return $dictionary;
    }

    public function split(?string $text, bool $sqlite, array $dictionary): array
    {
        if ($text === null || $dictionary === []) {
            return [$sqlite ? strtolower($text ?? '') : $text, []];
        }
        $remaining = $ids = [];
        foreach ($this->values($text, $sqlite) as $value) {
            $id = $dictionary['v:'.$value] ?? null;
            if ($id === null) {
                $remaining[] = $value;
            } else {
                $ids[$id] = $id;
            }
        }

        return [$sqlite ? implode(chr(31), $remaining) : json_encode($remaining, JSON_THROW_ON_ERROR), array_values($ids)];
    }

    private function values(?string $text, bool $sqlite): array
    {
        if ($text === null) {
            return [];
        }

        return $sqlite ? explode(chr(31), strtolower($text)) : json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }

    public function replaceActivities(?array $keys = null, array $oldRepresentatives = []): void
    {
        $postings = DB::table('audit_read_search_atom_activities');
        $old = (clone $postings)->whereIntegerInRaw('representative_id', $oldRepresentatives);
        $removed = $oldRepresentatives === [] ? collect() : $this->counts(clone $old);
        if ($oldRepresentatives !== []) {
            $old->delete();
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $ids = $sqlite ? 'json_each(member_atoms.atom_ids) as decoded'
            : "JSON_TABLE(member_atoms.atom_ids, '$[*]' COLUMNS (value INT PATH '$')) as decoded";
        $activities = DB::table('audit_read_activities as activity')->when($keys !== null, fn ($query) => $query->whereIn('activity.activity_key', $keys));
        $entries = (clone $activities)->join('audit_read_members as member', 'member.activity_key', '=', 'activity.activity_key')
            ->join('audit_read_search_member_atoms as member_atoms', 'member_atoms.audit_id', '=', 'member.audit_id')
            ->crossJoin(DB::raw($ids))->distinct()->select('decoded.value', 'activity.representative_id', 'activity.activity_at');
        $postings->insertUsing(['atom_id', 'representative_id', 'activity_at'], $entries);

        $added = $this->counts((clone $postings)->when($keys !== null, fn ($query) => $query
            ->whereIn('representative_id', $activities->select('activity.representative_id'))));
        foreach ($removed->keys()->merge($added->keys())->unique() as $id) {
            $delta = (int) $added->get($id) - (int) $removed->get($id);
            if ($delta !== 0) {
                DB::table('audit_read_search_atoms')->where('id', $id)->increment('activity_count', $delta);
            }
        }
    }

    private function counts(Builder $postings)
    {
        return $postings->groupBy('atom_id')->select('atom_id')->selectRaw('COUNT(*) AS amount')->pluck('amount', 'atom_id');
    }
}
