<?php

namespace App\Services;

use App\Models\Box;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only sources. Scope remains part of every identity; quantities never mix PCS with boxes. */
class OperationalDashboardSources
{
    private function byPart(Builder $query, string $column, string $part): Builder
    {
        $value = DB::getDriverName() === 'mysql' ? "CAST($column AS BINARY)" : $column;

        return $query->when($part !== '', fn ($q) => $q->whereRaw("INSTR($value, ?) > 0", [$part]));
    }

    private function byCustomer(Builder $query, string $column, string $customer): Builder
    {
        return $query->when($customer !== '', fn ($q) => $q->whereRaw("INSTR(LOWER($column), LOWER(?)) > 0", [$customer]));
    }

    public function stock(string $scope, array $filters, bool $byPallet = false): Builder
    {
        $part = $filters['part_number'];
        $customer = $filters['customer_name'];
        if ($scope === 'export') {
            $stock = DB::table('export_stock_boxes as b')
                ->leftJoin('export_stock_pallets as p', 'p.id', '=', 'b.current_pallet_id')
                ->leftJoin('export_planned_pallets as planned', 'planned.id', '=', 'p.export_planned_pallet_id')
                ->leftJoin('export_fulfillment_boxes as f', 'f.export_stock_box_id', '=', 'b.id')
                ->whereNull('b.deleted_at')->whereIn('b.state', ['received', 'stored'])
                ->selectRaw("'export' AS scope, 'box' AS record_kind, b.id AS record_id, b.box_number, b.part_number,
                    b.pcs_quantity, 1 AS box_quantity, p.id AS pallet_id, planned.position AS pallet_number,
                    p.location_code AS warehouse_location, b.first_received_at AS occurred_at,
                    CASE WHEN planned.ready_at IS NOT NULL THEN 'ready' WHEN f.placed_at IS NOT NULL THEN 'fulfilled'
                        WHEN f.id IS NOT NULL THEN 'reserved' WHEN b.state='received' THEN 'pending' ELSE 'spare' END AS status");
            if ($customer !== '') {
                if (app(ExportCustomerStockPolicy::class)->ready()) {
                    $owners = DB::table('export_box_customer_reservations as reservation')
                        ->join('export_customers as owner', 'owner.id', '=', 'reservation.export_customer_id')
                        ->whereColumn('reservation.export_stock_box_id', 'b.id')->selectRaw('1');
                    $stock->whereExists($this->byCustomer($owners, 'owner.name', $customer));
                } else {
                    $stock->whereRaw('1 = 0');
                }
            }

            return $this->byPart($stock, 'b.part_number', $part);
        }
        // Stock totals count shared historical boxes once; pallet contents retain every physical link.
        $positions = DB::table('pallet_boxes as link')->join('pallets as p', 'p.id', '=', 'link.pallet_id')
            ->join('stock_locations as l', 'l.pallet_id', '=', 'p.id')->whereNull('p.deleted_at')
            ->where('l.warehouse_location', '<>', 'Unknown')->groupBy('link.box_id');
        if ($byPallet) {
            $positions->groupBy('p.id')->selectRaw('link.box_id, p.id AS pallet_id, 1 AS position_count');
        } else {
            $positions->selectRaw('link.box_id, MIN(p.id) AS pallet_id, COUNT(DISTINCT p.id) AS position_count');
        }
        $boxes = Box::query()->active()->joinSub($positions, 'position', fn ($join) => $join->on('position.box_id', '=', 'boxes.id'))
            ->join('pallets as p', 'p.id', '=', 'position.pallet_id')->join('stock_locations as l', 'l.pallet_id', '=', 'p.id')
            ->selectRaw("'domestic' AS scope, 'box' AS record_kind, boxes.id AS record_id, boxes.box_number, boxes.part_number,
                boxes.pcs_quantity, 1 AS box_quantity, p.id AS pallet_id, p.pallet_number, l.warehouse_location,
                boxes.created_at AS occurred_at, CASE WHEN position.position_count>1 THEN 'multiple_locations'
                    WHEN boxes.assigned_delivery_order_id IS NULL THEN 'spare' ELSE 'reserved' END AS status")->toBase();
        $this->byPart($boxes, 'boxes.part_number', $part);
        if ($customer !== '') {
            $boxes->join('delivery_orders as destination', 'destination.id', '=', 'boxes.assigned_delivery_order_id');

            return DB::query()->fromSub($this->byCustomer($boxes, 'destination.customer_name', $customer), 'stock');
        }
        $legacy = DB::table('pallet_items as i')->join('pallets as p', 'p.id', '=', 'i.pallet_id')
            ->join('stock_locations as l', 'l.pallet_id', '=', 'p.id')->whereNull('p.deleted_at')
            ->where('l.warehouse_location', '<>', 'Unknown')->where('i.pcs_quantity', '>', 0)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('pallet_boxes as link')->whereColumn('link.pallet_id', 'p.id'))
            ->selectRaw("'domestic' AS scope, 'legacy' AS record_kind, i.id AS record_id, NULL AS box_number, i.part_number,
                i.pcs_quantity, i.box_quantity, p.id AS pallet_id, p.pallet_number, l.warehouse_location,
                l.stored_at AS occurred_at, 'legacy' AS status");

        return DB::query()->fromSub($boxes->unionAll($this->byPart($legacy, 'i.part_number', $part)), 'stock');
    }

    private function domesticReceipts(string $part, string $customer): Builder
    {
        $receipts = DB::table('stock_inputs as receipt')->whereNull('receipt.deleted_at');
        $totals = (clone $receipts)->selectRaw('receipt.id AS record_id, receipt.stored_at AS occurred_at, receipt.pcs_quantity, receipt.box_quantity');
        if ($customer !== '') {
            // Local receiving has no customer at the time of receipt.
            return $totals->whereRaw('1 = 0');
        }
        if ($part === '') {
            return $totals;
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $length = $sqlite ? 'json_array_length(receipt.part_numbers)' : 'JSON_LENGTH(receipt.part_numbers)';
        $partCount = "CASE WHEN JSON_VALID(receipt.part_numbers) THEN COALESCE($length, 0) ELSE 0 END";
        $firstPart = $sqlite ? "json_extract(receipt.part_numbers, '$[0]')" : "JSON_UNQUOTE(JSON_EXTRACT(receipt.part_numbers, '$[0]'))";
        $boxes = $receipts->join('stock_input_boxes as link', 'link.stock_input_id', '=', 'receipt.id')
            ->join('boxes as box', 'box.id', '=', 'link.box_id')
            ->whereRaw("($partCount) <> 1")
            ->selectRaw('receipt.id AS record_id, receipt.stored_at AS occurred_at, box.pcs_quantity, 1 AS box_quantity');

        // Keep the recorded total for a single part. Older mixed receipts need box details.
        $singlePart = $totals->leftJoin('pallet_items as item', 'item.id', '=', 'receipt.pallet_item_id')
            ->where(fn ($q) => $q->whereRaw("($partCount) = 1")
                ->orWhereNotExists(fn ($link) => $link->from('stock_input_boxes as link')->whereColumn('link.stock_input_id', 'receipt.id')->selectRaw('1')));
        $this->byPart($singlePart, "CASE ($partCount) WHEN 0 THEN item.part_number WHEN 1 THEN $firstPart END", $part);

        return $this->byPart($boxes, 'box.part_number', $part)->unionAll($singlePart);
    }

    public function movements(string $scope, string $kind, array $filters): Builder
    {
        $part = $filters['part_number'];
        $customer = $filters['customer_name'];
        if ($scope === 'domestic') {
            if ($kind === 'receipts') {
                return $this->domesticReceipts($part, $customer);
            }
            $withdrawals = DB::table('stock_withdrawals as w')->whereNull('w.deleted_at')->where('w.status', 'completed')
                ->selectRaw('w.id AS record_id, w.withdrawn_at AS occurred_at, w.pcs_quantity, w.box_quantity');
            if ($customer !== '') {
                $withdrawals->join('delivery_pick_sessions as session', 'session.id', '=', 'w.pick_session_id')
                    ->join('delivery_orders as destination', 'destination.id', '=', 'session.delivery_order_id');
                $this->byCustomer($withdrawals, 'destination.customer_name', $customer);
            }

            return $this->byPart($withdrawals, 'w.part_number', $part);
        }

        $movements = app(WarehouseReportService::class)->query(['scope' => $scope, 'kind' => $kind,
            'start_date' => '', 'end_date' => '', 'q' => '', 'part_number' => '', 'warehouse_location' => '',
            'customer_name' => '', 'user_id' => '', 'status' => ''])->reorder();
        $this->byPart($movements, 'records.part_number', $part);
        if ($customer === '' || $kind === 'shipments') {
            return $this->byCustomer($movements, 'records.customer_name', $customer);
        }
        if (! app(ExportCustomerStockPolicy::class)->ready()) {
            return $movements->whereRaw('1 = 0');
        }

        // The receipt audit keeps the original customer even if stock ownership changes later.
        $receivedFor = DB::getDriverName() === 'sqlite' ? "json_extract(receipt.new_values, '$.customer_id')"
            : "JSON_UNQUOTE(JSON_EXTRACT(receipt.new_values, '$.customer_id'))";
        $receiptCustomer = "CASE WHEN JSON_VALID(receipt.new_values) THEN $receivedFor END";
        $receipts = DB::table('audit_logs as receipt')->join('export_customers as owner', 'owner.id', '=', DB::raw($receiptCustomer))
            ->where('receipt.type', 'export_stock_receipt')->where('receipt.model', 'ExportStockBox')->where('receipt.action', 'received')
            ->whereNotNull('receipt.model_id')->select('receipt.model_id');

        return $movements->whereIn('records.record_id', $this->byCustomer($receipts, 'owner.name', $customer));
    }

    public function orders(string $scope, array $filters): Builder
    {
        $part = $filters['part_number'];
        $customer = $filters['customer_name'];
        if ($scope === 'export') {
            $fulfillment = app(ExportFulfillmentService::class);
            $ready = DB::table('export_planned_pallets')->groupBy('export_pallet_plan_id')
                ->selectRaw('export_pallet_plan_id, SUM(CASE WHEN ready_at IS NOT NULL THEN 1 ELSE 0 END) AS ready_pallets');
            $metrics = null;
            if ($part !== '') {
                $metrics = $this->byPart($fulfillment->itemMetrics(), 'item.part_number', $part);
                $matchingItems = DB::table('export_planned_pallet_items as item')->selectRaw('1')
                    ->whereColumn('item.export_planned_pallet_id', 'export_planned_pallets.id');
                $ready->whereExists($this->byPart($matchingItems, 'item.part_number', $part));
            }

            $orders = DB::query()->fromSub($fulfillment->overview(true, $metrics), 'o')
                ->leftJoinSub($ready, 'ready', fn ($j) => $j->on('ready.export_pallet_plan_id', '=', 'o.plan_id'))
                ->where(fn ($q) => $q->whereNull('o.archived_at')->orWhereNotNull('o.completed_at'))
                ->selectRaw("'export' AS scope, o.delivery_id AS record_id, o.plan_id AS report_id, o.plan_code AS reference, o.customer_name,
                    o.delivery_deadline AS deadline, 'box' AS unit, o.required_boxes AS required, o.fulfilled_boxes AS fulfilled,
                    o.reserved_boxes AS reserved, o.pallet_count, COALESCE(ready.ready_pallets,0) AS ready_pallets,
                    CASE WHEN o.fulfillment_status='complete' AND o.required_boxes>0 THEN 1 ELSE 0 END AS is_full,
                    CASE WHEN o.completed_at IS NOT NULL THEN 'shipped' ELSE o.fulfillment_status END AS status");

            return $this->byCustomer($orders, 'o.customer_name', $customer);
        }
        $items = $this->byPart(DB::table('delivery_order_items'), 'part_number', $part)->groupBy('delivery_order_id')
            ->selectRaw('delivery_order_id, SUM(quantity) AS required, SUM(COALESCE(fulfilled_quantity,0)) AS fulfilled,
                SUM(CASE WHEN COALESCE(fulfilled_quantity,0)<quantity THEN 1 ELSE 0 END) AS incomplete');

        $orders = DB::table('delivery_orders as o')->joinSub($items, 'i', fn ($j) => $j->on('i.delivery_order_id', '=', 'o.id'))
            ->whereNull('o.deleted_at')->whereIn('o.status', ['approved', 'processing', 'partial', 'completed'])
            // Split parents are containers; their active leaf deliveries carry the real demand.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('delivery_orders as child')->whereColumn('child.parent_delivery_order_id', 'o.id')->whereNull('child.deleted_at'))
            ->selectRaw("'domestic' AS scope, o.id AS record_id, o.id AS report_id, o.id AS reference, o.customer_name, o.delivery_date AS deadline,
                'PCS' AS unit, i.required, i.fulfilled, NULL AS reserved, NULL AS pallet_count, NULL AS ready_pallets,
                CASE WHEN i.required>0 AND i.incomplete=0 THEN 1 ELSE 0 END AS is_full, o.status");

        return $this->byCustomer($orders, 'o.customer_name', $customer);
    }

    public function issues(string $scope, array $filters): Builder
    {
        $part = $filters['part_number'];
        $customer = $filters['customer_name'];
        if ($scope === 'export') {
            $issues = DB::table('export_picking_issues as i')->leftJoin('export_planned_pallets as p', 'p.id', '=', 'i.export_planned_pallet_id')
                ->leftJoin('export_pallet_plans as plan', 'plan.id', '=', 'p.export_pallet_plan_id')
                ->leftJoin('export_delivery_plans as o', 'o.id', '=', 'plan.export_delivery_plan_id')
                ->selectRaw("'export' AS scope, i.id AS record_id, o.id AS order_id, o.plan_code AS reference,
                    i.box_number, i.issue_type, i.status, i.notes, i.created_at AS occurred_at,
                    CASE WHEN i.status IN ('returned','input_error') THEN 0 ELSE 1 END AS is_open");
            if ($part !== '') {
                $issues->leftJoin('export_stock_boxes as box', 'box.id', '=', 'i.export_stock_box_id')
                    ->leftJoin('part_settings as part', 'part.id', '=', 'i.part_setting_id');
                $this->byPart($issues, 'COALESCE(box.part_number, part.part_number)', $part);
            }

            return $this->byCustomer($issues, 'o.customer_name', $customer);
        }

        $issues = DB::table('delivery_issues as i')->leftJoin('delivery_pick_sessions as s', 's.id', '=', 'i.pick_session_id')
            ->selectRaw("'domestic' AS scope, i.id AS record_id, s.delivery_order_id AS order_id, s.delivery_order_id AS reference,
                i.scanned_code AS box_number, i.issue_type, i.status, i.notes, i.created_at AS occurred_at,
                CASE WHEN i.status='pending' THEN 1 ELSE 0 END AS is_open");
        if ($part !== '') {
            $issues->leftJoin('boxes as box', 'box.id', '=', 'i.box_id');
            $this->byPart($issues, 'box.part_number', $part);
        }
        if ($customer !== '') {
            $issues->join('delivery_orders as o', 'o.id', '=', 's.delivery_order_id');
            $this->byCustomer($issues, 'o.customer_name', $customer);
        }

        return $issues;
    }

    public function processing(string $scope, array $filters): Builder
    {
        if ($scope === 'export') {
            $process = DB::table('export_pallet_plans as p')->join('export_delivery_plans as o', 'o.id', '=', 'p.export_delivery_plan_id')
                ->where('p.status', '<>', 'cancelled')->whereNotNull('p.finalized_at')
                ->where(fn ($q) => $q->whereNull('o.deleted_at')->orWhereNotNull('p.completed_at'))
                ->leftJoin('users as actor', 'actor.id', '=', 'p.finalized_by')
                ->selectRaw("'export' AS scope, p.id AS record_id, o.plan_code AS reference, o.customer_name,
                    'Finalisasi terakhir → selesai' AS phase, p.finalized_at AS started_at, p.completed_at,
                    NULL AS first_scan, NULL AS last_scan, actor.name AS operator_name");
            return $this->filterProcess($process, 'export_delivery_plan_items', 'export_delivery_plan_id', $filters);
        }
        $scans = DB::table('delivery_pick_items')->groupBy('pick_session_id')
            ->selectRaw('pick_session_id, MIN(scanned_at) AS first_scan, MAX(scanned_at) AS last_scan');

        $process = DB::table('delivery_pick_sessions as s')->leftJoin('delivery_orders as o', 'o.id', '=', 's.delivery_order_id')
            ->leftJoinSub($scans, 'scan', fn ($j) => $j->on('scan.pick_session_id', '=', 's.id'))
            ->leftJoin('users as actor', 'actor.id', '=', 's.created_by')
            ->selectRaw("'domestic' AS scope, s.id AS record_id, s.delivery_order_id AS reference, o.customer_name,
                'Picking → selesai' AS phase, s.started_at, s.completed_at, scan.first_scan, scan.last_scan, actor.name AS operator_name");

        return $this->filterProcess($process, 'delivery_order_items', 'delivery_order_id', $filters);
    }

    private function filterProcess(Builder $process, string $itemTable, string $orderKey, array $filters): Builder
    {
        if ($filters['part_number'] !== '') {
            $items = DB::table($itemTable)->whereColumn($orderKey, 'o.id')->selectRaw('1');
            $process->whereExists($this->byPart($items, 'part_number', $filters['part_number']));
        }

        return $this->byCustomer($process, 'o.customer_name', $filters['customer_name']);
    }
}
