<?php

namespace App\Http\Controllers;

use App\Exports\OperationalReportsExport;
use App\Exports\ReportCursor;
use App\Exports\ReportSnapshot;
use App\Exports\StockInputExport;
use App\Exports\StreamingWorkbook;
use App\Models\StockInput;
use App\Models\User;
use App\Services\OperationalReportService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{

    public function operationalReports(Request $request)
    {
        $data = app(OperationalReportService::class)->build($request);
        return view('operator.reports.operational', $data);
    }

    public function exportOperationalExcel(Request $request)
    {
        if ($request->has('scope')) {
            $data = app(\App\Services\OperationalDashboardService::class)->build($request, true);
            return Excel::download(new \App\Exports\OperationalDashboardExport($data),
                'dashboard_'.$data['filters']['scope'].'_'.now()->format('Ymd_His').'.xlsx', ExcelFormat::XLSX);
        }
        $data = (object) app(OperationalReportService::class)->build($request, true);
        $start = $data->start;
        $end = $data->end;
        $rangeLabel = $data->rangeLabel;

        $summaryRows = [[
            'range' => $rangeLabel,
            'start_date' => optional($start)->format('d M Y'),
            'end_date' => optional($end)->format('d M Y'),
            'fulfillment_rate' => $data->fulfillmentRate . '%',
        ]];

        $exportData = [
            'summary_headings' => ['Range', 'Start Date', 'End Date', 'Fulfillment Rate'],
            'summary_rows' => $summaryRows,
            'current_headings' => ['Box', 'Part', 'PCS', 'Pallet', 'Lokasi', 'Tanggal Masuk'],
            'current_rows' => $data->currentHandling->map(fn ($row) => [
                $row->box_number,
                $row->part_number,
                $row->pcs_quantity,
                $row->pallet_number,
                $row->warehouse_location ?? 'Unknown',
                optional($row->created_at)->format('d M Y H:i'),
            ])->toArray(),
            'matching_headings' => ['Order', 'Customer', 'Delivery Date', 'Required', 'Fulfilled', 'Rate', 'Status'],
            'matching_rows' => $data->matchingReport->map(fn ($row) => [
                $row['order_id'],
                $row['customer'],
                $row['delivery_date'],
                $row['required'],
                $row['fulfilled'],
                $row['rate'] . '%',
                $row['status'],
            ])->toArray(),
            'processing_headings' => ['Session', 'Order', 'Started', 'Completed', 'Duration (min)', 'Scan Duration (min)'],
            'processing_rows' => $data->processingReport->map(fn ($row) => [
                $row['session_id'],
                $row['order_id'],
                $row['started_at'],
                $row['completed_at'],
                $row['duration_min'],
                $row['scan_duration_min'],
            ])->toArray(),
            'throughput_headings' => ['Date', 'Inbound PCS', 'Outbound PCS'],
            'throughput_rows' => collect($data->throughputDays)->map(fn ($row) => [
                $row['date'],
                $row['inbound_pcs'],
                $row['outbound_pcs'],
            ])->toArray(),
            'peak_headings' => ['Hour', 'Inbound PCS', 'Outbound PCS'],
            'peak_rows' => $data->peakHours->map(fn ($row) => [
                $row['hour'],
                $row['inbound_pcs'],
                $row['outbound_pcs'],
            ])->toArray(),
            'delivery_trend_headings' => ['Period', 'Planned Qty', 'Actual Qty'],
            'delivery_trend_rows' => collect($data->deliveryTrend ?? [])->map(fn ($row) => [
                $row['label'] ?? '- ',
                $row['planned_qty'] ?? 0,
                $row['actual_qty'] ?? 0,
            ])->toArray(),
            'mismatch_headings' => ['Order', 'Scanned', 'Issue Type', 'Status', 'Tanggal'],
            'mismatch_rows' => $data->issueList->map(fn ($row) => [
                $row['order_id'],
                $row['scanned_code'],
                $row['issue_type'],
                $row['status'],
                $row['created_at'],
            ])->toArray(),
            'fulfillment_headings' => ['Order', 'Customer', 'Delivery Date', 'Required', 'Fulfilled', 'Rate', 'Status'],
            'fulfillment_rows' => $data->fulfillmentRows->map(fn ($row) => [
                $row['order_id'],
                $row['customer'],
                $row['delivery_date'],
                $row['required'],
                $row['fulfilled'],
                $row['rate'] . '%',
                $row['status'],
            ])->toArray(),
            'audit_headings' => ['Type', 'Action', 'Model', 'Model ID', 'Description', 'User', 'Date'],
            'audit_rows' => $data->auditLogs->map(fn ($log) => [
                $log->type,
                $log->action,
                $log->model,
                $log->model_id,
                $log->description,
                $log->user_id,
                $log->created_at->format('d M Y H:i'),
            ])->toArray(),
        ];

        return Excel::download(
            new OperationalReportsExport($exportData),
            'operational_reports_' . now()->format('Ymd_His') . '.xlsx',
            ExcelFormat::XLSX,
            ['includeCharts' => true]
        );
    }
    /**
     * Show withdrawal history report
     */
    public function withdrawalReport(Request $request)
    {
        return app(ShipmentReportController::class)->index($request, app(\App\Services\ShipmentReportService::class));
    }

    /**
     * Show stock input history report
     */
    public function stockInputReport(Request $request)
    {
        if ($this->exportScope($request)) {
            $request->merge(['kind'=>'receipts']);
            return app(WarehouseReportController::class)->index($request,app(\App\Services\WarehouseReportService::class));
        }
        // Get stock inputs from stock_inputs table
        $query = StockInput::with([
            'pallet',
            'user',
            'boxes' => function ($boxQuery) {
                $boxQuery
                    ->withTrashed()
                    ->select('boxes.id', 'boxes.box_number', 'boxes.part_number', 'boxes.pcs_quantity', 'boxes.is_withdrawn', 'boxes.deleted_at');
            },
        ]);

        // Date range filter
        if ($request->filled('start_date')) {
            $query->where('stored_at', '>=', $request->input('start_date').' 00:00:00');
        }

        if ($request->filled('end_date')) {
            $nextDay = \Carbon\CarbonImmutable::parse($request->input('end_date'))->addDay()->toDateString();
            $query->where('stored_at', '<', $nextDay.' 00:00:00');
        }

        // Part number filter
        if ($request->filled('part_number')) {
            $partNumber = (string) $request->input('part_number');

            $query->whereHas('boxes', function ($q) use ($partNumber) {
                $q->withTrashed();
                $q->where('boxes.part_number', 'like', '%' . $partNumber . '%');
            });
        }

        // Location filter
        if ($request->filled('warehouse_location')) {
            $query->where('warehouse_location', 'like', '%' . request()->input('warehouse_location') . '%');
        }

        $stockInputs = $query->orderByDesc('stored_at')->orderByDesc('id')->paginate(15);

        $stockInputs->getCollection()->transform(function (StockInput $input) {
            $boxAuditItems = $this->buildBoxAuditItems($input);
            $boxIds = collect($boxAuditItems)->pluck('id')->values()->all();
            $boxIdLabels = collect($boxAuditItems)->pluck('label')->values()->all();
            $partSummaries = $input->boxes
                ->groupBy('part_number')
                ->map(function ($boxes, $partNumber) {
                    return [
                        'part_number' => (string) $partNumber,
                        'box_quantity' => (int) $boxes->count(),
                        'pcs_quantity' => (int) $boxes->sum('pcs_quantity'),
                    ];
                })
                ->values()
                ->all();

            $input->setAttribute('box_ids', $boxIds);
            $input->setAttribute('box_id_labels', $boxIdLabels);
            $input->setAttribute('box_audit_items', $boxAuditItems);
            $input->setAttribute('part_summaries', $partSummaries);
            return $input;
        });

        // Get statistics from stock_inputs table
        $totals = StockInput::query()->selectRaw('COUNT(*) AS records, COALESCE(SUM(pcs_quantity), 0) AS pcs,
            COALESCE(SUM(box_quantity), 0) AS boxes')->first();
        $totalRecords = (int) $totals->records;
        $totalPcs = $totals->pcs + 0;
        $totalBoxesRaw = $totals->boxes + 0;
        
        // Calculate actual boxes based on PCS average
        if ($totalBoxesRaw > 0 && $totalPcs > 0) {
            $pcsPerBox = $totalPcs / $totalBoxesRaw;
            $totalBoxes = ceil($totalPcs / $pcsPerBox);
        } else {
            $totalBoxes = 0;
        }

        // Get unique warehouse locations from stock_inputs
        $locations = StockInput::distinct('warehouse_location')->pluck('warehouse_location');

        return \App\Support\ReportPageResponse::make($request, 'operator.reports.stock-input', [
            'stockInputs' => $stockInputs,
            'totalRecords' => $totalRecords,
            'totalItems' => $totalPcs,
            'totalBoxes' => $totalBoxes,
            'locations' => $locations,
            'filters' => [
                'start_date' => $request->input('start_date'),
                'end_date' => $request->input('end_date'),
                'part_number' => $request->input('part_number'),
                'warehouse_location' => $request->input('warehouse_location'),
            ]
        ]);
    }

    /**
     * Export withdrawal report to Excel
     */
    public function exportWithdrawalCsv(Request $request)
    {
        return app(ShipmentReportController::class)->export($request, app(\App\Services\ShipmentReportService::class));
    }

    /**
     * Export stock input report to Excel
     */
    public function exportStockInputCsv(Request $request)
    {
        if ($this->exportScope($request)) {
            $request->merge(['kind'=>'receipts']);
            return app(WarehouseReportController::class)->export($request,app(\App\Services\WarehouseReportService::class));
        }
        $query = StockInput::query()
            ->select([
                'id',
                'stored_at',
                'user_id',
                'pcs_quantity',
                'box_quantity',
                'part_numbers',
                'warehouse_location',
            ])
            ->with([
                'user:id,name',
                'boxes' => function ($boxQuery) {
                    $boxQuery
                        ->withTrashed()
                        ->select('boxes.id', 'boxes.box_number', 'boxes.part_number', 'boxes.pcs_quantity', 'boxes.is_withdrawn', 'boxes.deleted_at');
                },
            ]);

        if ($request->filled('start_date')) {
            $query->where('stored_at', '>=', $request->input('start_date').' 00:00:00');
        }

        if ($request->filled('end_date')) {
            $nextDay = \Carbon\CarbonImmutable::parse($request->input('end_date'))->addDay()->toDateString();
            $query->where('stored_at', '<', $nextDay.' 00:00:00');
        }

        if ($request->filled('part_number')) {
            $partNumber = (string) $request->input('part_number');
            $query->whereHas('boxes', function ($q) use ($partNumber) {
                $q->withTrashed();
                $q->where('boxes.part_number', 'like', '%' . $partNumber . '%');
            });
        }

        if ($request->filled('warehouse_location')) {
            $query->where('warehouse_location', 'like', '%' . request()->input('warehouse_location') . '%');
        }

        $inputs = function () use ($query) {
            foreach (ReportCursor::newestBatches($query, 'stored_at') as $batch) {
                foreach ($batch as $input) {
                    $boxAuditItems = $this->buildBoxAuditItems($input);
                    $input->setAttribute('box_ids', array_column($boxAuditItems, 'id'));
                    $input->setAttribute('box_id_labels', array_column($boxAuditItems, 'label'));
                    yield $input;
                }
            }
        };
        $sheet = (new StockInputExport)->stream($inputs());
        $name = 'stock_input_report_'.now()->format('Ymd_His').'.xlsx';

        return ReportSnapshot::read(fn () => (new StreamingWorkbook)->download([$sheet], $name));
    }

    private function exportScope(Request $request): bool
    {
        $request->validate(['scope'=>'nullable|in:domestic,export']);
        $export = $request->input('scope','domestic')==='export';
        if (!$export) $request->validate(['start_date'=>'nullable|date_format:Y-m-d',
            'end_date'=>['nullable','date_format:Y-m-d', ...($request->filled('start_date')?['after_or_equal:start_date']:[])],
            'part_number'=>'nullable|string|max:100', 'warehouse_location'=>'nullable|string|max:100',
            'user_id'=>'nullable|integer|min:1|exists:users,id', 'status'=>'nullable|string|max:30'],
            ['end_date.after_or_equal'=>'Tanggal akhir harus sama dengan atau setelah tanggal awal.',
                'start_date.date_format'=>'Tanggal awal tidak valid.', 'end_date.date_format'=>'Tanggal akhir tidak valid.']);
        return $export;
    }

    private function buildBoxAuditItems(StockInput $input): array
    {
        return $input->boxes
            ->map(function ($box) {
                $boxId = (int) $box->id;
                $boxNumber = (string) $box->box_number;
                $isDeleted = $box->deleted_at !== null;
                $isWithdrawn = (bool) ($box->is_withdrawn ?? false);

                $status = 'active';
                $label = $boxNumber ?: (string) $boxId;

                if ($isDeleted && !$isWithdrawn) {
                    $status = 'deleted_not_shipped';
                    $label .= ' [DELETED - BUKAN TERKIRIM]';
                } elseif ($isDeleted && $isWithdrawn) {
                    $status = 'deleted_shipped';
                    $label .= ' [DELETED - TERKIRIM]';
                }

                return [
                    'id' => $boxId,
                    'status' => $status,
                    'label' => $label,
                ];
            })
            ->values()
            ->all();
    }
}
