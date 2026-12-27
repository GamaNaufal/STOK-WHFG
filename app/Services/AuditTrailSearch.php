<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

class AuditTrailSearch
{
    private const FIELDS = [
        'box_number', 'source_box_number', 'old_box_number', 'new_box_number', 'replacement_box_number',
        'scanned_code', 'part_number', 'pallet_number', 'from_pallet_number', 'to_pallet_number',
        'pallet', 'from_pallet', 'to_pallet', 'destination_pallet', 'location', 'location_code', 'warehouse_location',
        'from_location', 'to_location', 'from_location_code', 'to_location_code', 'destination_location',
        'plan_code', 'delivery_code', 'delivery_reference', 'customer_name',
        'reference', 'batch_reference', 'activity_reference', 'withdrawal_batch_id', 'reason', 'qa_notes',
    ];

    private const LISTS = ['box_numbers', 'part_numbers'];

    public function mysqlIndexText(?string ...$snapshots): ?string
    {
        $values = [];
        foreach (array_unique(array_filter($snapshots, fn ($value) => $value !== null), SORT_STRING) as $snapshot) {
            $decoded = json_decode($snapshot);
            // Round-trip the bytes to rule out duplicate keys and non-canonical escapes.
            if (json_last_error() !== JSON_ERROR_NONE || json_encode($decoded) !== $snapshot
                || ! $this->mysqlSearchableValues($decoded, $values)) {
                return null;
            }
        }

        return json_encode(array_values(array_unique($values)), JSON_THROW_ON_ERROR);
    }

    private function mysqlSearchableValues(mixed $node, array &$values): bool
    {
        if (! is_object($node) && ! is_array($node)) {
            return true;
        }
        foreach ($node as $key => $value) {
            // MySQL lowers the serialized document before evaluating the JSON paths.
            if (is_string($key) && $key !== strtolower($key)) {
                return false;
            }
            if (in_array($key, self::FIELDS, true)) {
                if (is_array($value) || is_object($value)) {
                    return false;
                }
                if (is_string($value)) {
                    $values[] = $value;
                }
            } elseif (in_array($key, self::LISTS, true)) {
                if (! is_array($value)) {
                    return false;
                }
                foreach ($value as $element) {
                    if (is_array($element) || is_object($element)) {
                        return false;
                    }
                    if (is_string($element)) {
                        $values[] = $element;
                    }
                }
            } elseif (! $this->mysqlSearchableValues($value, $values)) {
                return false;
            }
        }

        return true;
    }

    public function mysqlGrams(?string $document, ?string $description): ?string
    {
        if ($document === null || strlen($document) + strlen($description ?? '') > 8192) {
            return null;
        }
        $values = json_decode($document, true, flags: JSON_THROW_ON_ERROR);
        $values[] = $description ?? '';
        $tokens = [];
        foreach ($values as $value) {
            if (preg_match('/[^\x20-\x7e]/', $value)) {
                // Unicode collation equivalents must still go through the exact SQL predicate.
                return null;
            }
            $tokens += $this->asciiTokens($value);
        }

        return implode(' ', array_keys($tokens));
    }

    private function asciiTokens(string $text): array
    {
        $text = strtolower($text);
        $tokens = [];
        $length = strlen($text) - 2;
        for ($offset = 0; $offset < $length; $offset++) {
            $tokens['g'.bin2hex(substr($text, $offset, 3))] = true;
        }

        return $tokens;
    }

    public function matchingKeys(string $term, object $state, bool $allowTrigram): Builder
    {
        $trigram = $allowTrigram && $state->trigram;
        $compact = (bool) ($state->compact_search ?? false);
        $direct = $trigram && ($state->fts_keys ?? false) && mb_strlen(mb_strtolower($term)) >= 3
            && ! preg_match('/^(?:#|DO(?:\s+#?\s*|#\s*)|TRX-)[0-9]{1,18}$/iD', $term)
            && ! str_contains($term, "\0") && ! str_contains($term, chr(31))
            && (! $compact || ! preg_match('/[^\x20-\x7e]/', $term));
        $keys = $this->indexedMatchingKeys($term, $trigram, (bool) ($state->references_index ?? false), $direct, $compact);
        if ($direct) {
            // On LOWER(text) with the case-sensitive tokenizer, a quoted ASCII phrase is the literal LIKE substring.
            $fts = $compact ? 'audit_read_search_fts' : 'audit_read_trigrams';
            $keys->unionAll(DB::table($fts)->select('activity_key')->whereRaw("{$fts} MATCH ?", [$this->sqlitePhrase($term)])
                ->when(! $compact, fn ($query) => $query->whereRaw("LOWER(search_text) LIKE ? ESCAPE '!'", [$this->pattern($term)])));
        }

        return DB::query()->fromSub($keys, 'matching_activity_keys')->select('activity_key')->distinct();
    }

    public function matchingAtoms(string $term, object $state, bool $allowTrigram): Collection
    {
        if (! $allowTrigram || ! ($state->search_atoms ?? false) || strlen($term) < 3
            || preg_match('/[^\x20-\x7e]/', $term)
            || preg_match('/^(?:#|DO(?:\s+#?\s*|#\s*)|TRX-)[0-9]{1,18}$/iD', $term)) {
            return collect();
        }
        $sqlite = DB::getDriverName() === 'sqlite';
        if (! $sqlite && ! self::mysqlTrigramSupported()) {
            return collect();
        }

        return DB::table('audit_read_search_atoms')->where('activity_count', '>', 0)
            ->whereRaw($sqlite ? "value LIKE ? ESCAPE '!'" : "JSON_SEARCH(LOWER(value), 'one', ?, '!') IS NOT NULL", [$this->pattern($term)])
            ->get(['id', 'activity_count']);
    }

    private function indexedMatchingKeys(string $term, bool $trigram, bool $references, bool $skipDocuments, bool $compact): Builder
    {
        if (preg_match('/^#([0-9]{1,18})$/D', $term, $id)) {
            return DB::table('audit_read_members')->where('audit_id', (int) $id[1])->select('activity_key');
        }

        $delivery = preg_match('/^DO(?:\s+#?\s*|#\s*)([0-9]{1,18})$/iD', $term, $order);
        $receipt = preg_match('/^TRX-([0-9]{1,18})$/iD', $term, $batch);
        if ($delivery && $references) {
            return $this->keysFor($this->orderReferences((int) $order[1]));
        }
        if ($receipt) {
            $id = (int) $batch[1];

            $headers = DB::table('audit_logs')->where('type', 'export_receiving_batch')->where('model', 'ExportReceivingBatch')
                ->where('model_id', $id)->select('id as audit_id');

            return DB::table('audit_read_members')->where('activity_key', 'receive-export:'.$id)->select('activity_key')
                ->unionAll($this->keysFor($headers));
        }

        $explicit = $delivery;
        if ($explicit || str_contains($term, "\0") || str_contains($term, chr(31))) {
            $logs = DB::table('audit_logs')->select('audit_logs.id as audit_id');
            $this->addMatchColumn($logs, $term);

            return $this->keysFor(DB::query()->fromSub($logs, 'search_entries')->select('audit_id')->where('matches_search', 1));
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $pattern = $this->pattern($term);
        $documents = DB::table('audit_read_members as document')->select('document.activity_key');
        if ($skipDocuments) {
            $documents->whereRaw('1 = 0');
        } elseif ($sqlite) {
            $normalized = mb_strtolower($term);
            if ($trigram && mb_strlen($normalized) >= 3) {
                $fts = $compact ? 'audit_read_search_fts' : 'audit_read_trigrams';
                $documents->join($fts, $fts.'.rowid', '=', 'document.audit_id')
                    ->whereRaw("{$fts} MATCH ?", [$this->sqlitePhrase($term)]);
            }
            $documents->whereRaw("LOWER(document.search_text) LIKE ? ESCAPE '!'", [$pattern]);
        } else {
            $exact = fn ($query) => $query
                ->whereRaw("LOWER(document.search_description) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("JSON_SEARCH(LOWER(document.search_text), 'one', ?, '!') IS NOT NULL", [$pattern]);
            $documents->where($exact);
            $tokens = $trigram && ! preg_match('/[^\x20-\x7e]/', $term) && self::mysqlTrigramSupported()
                ? array_keys($this->asciiTokens($term)) : [];
            if ($tokens !== []) {
                // Use the trailing gram for candidates, often the numeric suffix of a part or box code.
                // The original string predicate remains the final check, including punctuation.
                $boolean = '+'.end($tokens);
                $unindexed = DB::table('audit_read_mysql_grams')->where('indexed', false)->select('audit_id');
                if ($compact) {
                    $other = $documents->joinSub($unindexed, 'text_candidates', 'text_candidates.audit_id', '=', 'document.audit_id');
                    $documents = DB::table('audit_read_mysql_grams as document')->select('document.activity_key')
                        ->whereRaw('MATCH (terms) AGAINST (? IN BOOLEAN MODE)', [$boolean])->where($exact)->unionAll($other);
                } else {
                    $candidates = DB::table('audit_read_mysql_grams')->select('audit_id')->whereRaw('MATCH (terms) AGAINST (? IN BOOLEAN MODE)', [$boolean])
                        ->unionAll($unindexed);
                    $documents->joinSub($candidates, 'text_candidates', 'text_candidates.audit_id', '=', 'document.audit_id');
                }
            }
            $fallback = DB::table('audit_read_members as document')->join('audit_logs', 'audit_logs.id', '=', 'document.audit_id')
                ->where('document.search_legacy', true)->select('document.activity_key')
                ->where(fn ($query) => $query->whereRaw($this->matchSnapshot('old_values', false), [$pattern])
                    ->orWhereRaw($this->matchSnapshot('new_values', false), [$pattern]));
            $documents->unionAll($fallback);
        }

        $actors = DB::table('users')->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])->select('id');
        $documents->unionAll($this->keysFor(DB::table('audit_logs')->whereIn('user_id', $actors)->select('id as audit_id')));
        $inputs = DB::table('stock_input_boxes')->join('boxes', 'boxes.id', '=', 'stock_input_boxes.box_id')
            ->whereRaw("LOWER(boxes.box_number) LIKE ? ESCAPE '!'", [$pattern])->select('stock_input_boxes.stock_input_id');
        $documents->unionAll($this->keysFor(DB::table('audit_logs')->where('type', 'stock_input')->where('model', 'StockInput')
            ->whereIn('model_id', $inputs)->select('id as audit_id')));
        if (preg_match('/^[1-9][0-9]{0,17}$/D', $term)) {
            if ($references) {
                $documents->unionAll($this->keysFor($this->orderReferences((int) $term)));
            } else {
                [$conditions, $bindings] = $this->matchDelivery((int) $term, $sqlite);
                $documents->unionAll($this->keysFor(DB::table('audit_logs')->select('id as audit_id')->whereRaw(implode(' OR ', $conditions), $bindings)));
            }
        }

        return $documents;
    }

    private function keysFor(Builder $ids): Builder
    {
        return DB::query()->fromSub($ids, 'hits')->join('audit_read_members', 'audit_read_members.audit_id', '=', 'hits.audit_id')
            ->select('audit_read_members.activity_key');
    }

    private function sqlitePhrase(string $term): string
    {
        return '"'.str_replace('"', '""', mb_strtolower($term)).'"';
    }

    public static function mysqlTrigramSupported(): bool
    {
        $variables = collect(DB::select("SHOW VARIABLES WHERE Variable_name IN ('innodb_ft_min_token_size',
            'innodb_ft_max_token_size', 'innodb_ft_user_stopword_table', 'innodb_ft_server_stopword_table')"))->pluck('Value', 'Variable_name');

        return $variables->has(['innodb_ft_min_token_size', 'innodb_ft_max_token_size'])
            && (int) $variables['innodb_ft_min_token_size'] <= 7 && (int) $variables['innodb_ft_max_token_size'] >= 7
            && ! $variables->get('innodb_ft_user_stopword_table') && ! $variables->get('innodb_ft_server_stopword_table');
    }

    private function orderReferences(int $order): Builder
    {
        return DB::table('audit_read_references')->where('reference', (string) $order)->select('audit_id');
    }

    public function deliveryValue(string $column, bool $sqlite): string
    {
        $value = "JSON_EXTRACT({$this->validJson($column)}, '$.delivery_order_id')";

        return $sqlite ? "CAST({$value} AS TEXT)" : "JSON_UNQUOTE({$value})";
    }

    public function addMatchColumn(Builder $entries, string $term): void
    {
        $sqlite = $entries->getConnection()->getDriverName() === 'sqlite';
        $conditions = $bindings = [];

        // Treat a prefixed number as an exact reference instead of matching stock labels containing it.
        if (preg_match('/^#([0-9]{1,18})$/D', $term, $match)) {
            $conditions[] = 'audit_logs.id = ?';
            $bindings[] = (int) $match[1];
        } elseif (preg_match('/^DO(?:\s+#?\s*|#\s*)([0-9]{1,18})$/iD', $term, $match)) {
            [$conditions, $bindings] = $this->matchDelivery((int) $match[1], $sqlite);
        } elseif (preg_match('/^TRX-([0-9]{1,18})$/iD', $term, $match)) {
            $batch = (int) $match[1];
            $conditions[] = "(audit_logs.type = 'export_receiving_batch' AND audit_logs.model = 'ExportReceivingBatch' AND audit_logs.model_id = ?)";
            $conditions[] = 'receipt.export_receiving_batch_id = ?';
            $bindings = [$batch, $batch];
        } else {
            $pattern = $this->pattern($term);
            foreach (['old_values', 'new_values'] as $column) {
                $conditions[] = $this->matchSnapshot($column, $sqlite);
                $bindings[] = $pattern;
            }
            $conditions[] = "LOWER(audit_logs.description) LIKE ? ESCAPE '!'";
            $conditions[] = "EXISTS (SELECT 1 FROM users WHERE users.id = audit_logs.user_id AND LOWER(users.name) LIKE ? ESCAPE '!')";
            $conditions[] = "(
                audit_logs.type = 'stock_input' AND audit_logs.model = 'StockInput' AND EXISTS (
                    SELECT 1 FROM stock_input_boxes
                    JOIN boxes ON boxes.id = stock_input_boxes.box_id
                    WHERE stock_input_boxes.stock_input_id = audit_logs.model_id AND LOWER(boxes.box_number) LIKE ? ESCAPE '!'
                )
            )";
            array_push($bindings, $pattern, $pattern, $pattern);
            if (preg_match('/^[1-9][0-9]{0,17}$/D', $term)) {
                [$deliveryConditions, $deliveryBindings] = $this->matchDelivery((int) $term, $sqlite);
                $conditions = array_merge($conditions, $deliveryConditions);
                $bindings = array_merge($bindings, $deliveryBindings);
            }
        }

        $entries->selectRaw('CASE WHEN '.implode(' OR ', $conditions).' THEN 1 ELSE 0 END AS matches_search', $bindings);
    }

    private function pattern(string $term): string
    {
        return '%'.strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function matchDelivery(int $order, bool $sqlite): array
    {
        $conditions = ["(audit_logs.model = 'DeliveryOrder' AND audit_logs.model_id = ?)"];
        foreach (['old_values', 'new_values'] as $column) {
            $conditions[] = $this->deliveryValue($column, $sqlite).' = ?';
        }

        return [$conditions, [$order, (string) $order, (string) $order]];
    }

    private function matchSnapshot(string $column, bool $sqlite): string
    {
        $json = $this->validJson($column);
        if (! $sqlite) {
            $paths = array_map(fn ($field) => "'\$**.{$field}'", self::FIELDS);
            $paths = array_merge($paths, array_map(fn ($field) => "'\$**.{$field}[*]'", self::LISTS));

            return "JSON_SEARCH(LOWER({$json}), 'one', ?, '!', ".implode(', ', $paths).') IS NOT NULL';
        }

        return "EXISTS (
            SELECT 1 FROM json_tree({$json}) AS value
            WHERE value.type = 'text' AND LOWER(value.atom) LIKE ? ESCAPE '!'
                AND ".$this->sqliteSearchableValue($json)."
        )";
    }

    public function sqliteIndexText(): string
    {
        $text = [];
        foreach (['old_values', 'new_values'] as $column) {
            $json = $this->validJson($column);
            $value = $this->sqliteLikeText('value.atom');
            $text[] = "COALESCE((SELECT GROUP_CONCAT({$value}, CHAR(31)) FROM json_tree({$json}) AS value
                WHERE value.type = 'text' AND ".$this->sqliteSearchableValue($json)."), '')";
        }
        $description = 'COALESCE('.$this->sqliteLikeText('audit_logs.description').", '')";

        return "(CASE WHEN audit_logs.old_values COLLATE BINARY IS audit_logs.new_values COLLATE BINARY
            THEN {$text[1]} ELSE {$text[0]} || CHAR(31) || {$text[1]} END) || CHAR(31) || {$description}";
    }

    private function sqliteLikeText(string $value): string
    {
        // SQLite LIKE ends at a NUL. Preserve that boundary independently for each value.
        return "CASE WHEN INSTR({$value}, CHAR(0)) > 0 THEN SUBSTR({$value}, 1, INSTR({$value}, CHAR(0)) - 1) ELSE {$value} END";
    }

    private function sqliteSearchableValue(string $json): string
    {
        $fields = "'".implode("', '", self::FIELDS)."'";
        $lists = "'".implode("', '", self::LISTS)."'";

        return "(value.key IN ({$fields}) OR (typeof(value.key) = 'integer' AND EXISTS (
            SELECT 1 FROM json_tree({$json}) AS parent WHERE parent.id = value.parent AND parent.key IN ({$lists})
        )))";
    }

    private function validJson(string $column): string
    {
        return "CASE WHEN JSON_VALID(audit_logs.{$column}) THEN audit_logs.{$column} END";
    }
}
