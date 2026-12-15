<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;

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
            $pattern = '%'.strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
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

    private function matchDelivery(int $order, bool $sqlite): array
    {
        $conditions = ["(audit_logs.model = 'DeliveryOrder' AND audit_logs.model_id = ?)"];
        foreach (['old_values', 'new_values'] as $column) {
            $value = "JSON_EXTRACT({$this->validJson($column)}, '$.delivery_order_id')";
            $conditions[] = $sqlite ? "CAST({$value} AS TEXT) = ?" : "JSON_UNQUOTE({$value}) = ?";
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

        $fields = "'".implode("', '", self::FIELDS)."'";
        $lists = "'".implode("', '", self::LISTS)."'";

        return "EXISTS (
            SELECT 1 FROM json_tree({$json}) AS value
            WHERE value.type = 'text' AND LOWER(value.atom) LIKE ? ESCAPE '!'
                AND (value.key IN ({$fields}) OR (
                    typeof(value.key) = 'integer' AND EXISTS (
                        SELECT 1 FROM json_tree({$json}) AS parent
                        WHERE parent.id = value.parent AND parent.key IN ({$lists})
                    )
                ))
        )";
    }

    private function validJson(string $column): string
    {
        return "CASE WHEN JSON_VALID(audit_logs.{$column}) THEN audit_logs.{$column} END";
    }
}
