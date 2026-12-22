<?php

namespace App\Http\Controllers;

use App\Models\ReportExport;
use App\Services\ReportExports;
use App\Services\ShipmentReportService;
use Illuminate\Http\Request;

class ReportExportController extends Controller
{
    public function start(Request $request, ReportExports $exports)
    {
        $kind = $request->route('kind');
        $filters = $kind === 'audit'
            ? app(AuditController::class)->filters($request)
            : app(ShipmentReportService::class)->filters($request);
        $report = $exports->start($request->user(), $kind, $filters);

        return redirect()->route($this->routeName($request, 'status'), $report);
    }

    public function status(Request $request, string $report, ReportExports $exports)
    {
        $report = $this->ownedReport($request, $report);
        if ($report->expires_at->isPast() && in_array($report->status, ['queued', 'running'], true)) {
            ReportExport::whereKey($report->id)->whereIn('status', ['queued', 'running'])->where('expires_at', '<=', now())
                ->update(['status' => 'failed', 'expires_at' => now()->addDay()]);
            $report->refresh();
        }
        abort_if($report->expires_at->isPast(), 410);

        return response()->view('shared.report-export-status', [
            'report' => $report, 'available' => $report->status === 'failed' && $exports->available(),
            'downloadRoute' => $this->routeName($request, 'file'),
            'retryRoute' => $this->routeName($request, 'retry'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function file(Request $request, string $report, ReportExports $exports)
    {
        $report = $this->ownedReport($request, $report);
        abort_unless($report->status === 'ready' && $report->expires_at->isFuture() && is_file($exports->path($report)), 404);

        return response()->download($exports->path($report), $report->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function retry(Request $request, string $report, ReportExports $exports)
    {
        $report = $this->ownedReport($request, $report);
        abort_unless($report->status === 'failed' && $report->expires_at->isFuture(), 409);
        $report = $exports->start($request->user(), $report->kind, $report->filters, $report);

        return redirect()->route($this->routeName($request, 'status'), $report);
    }

    private function ownedReport(Request $request, string $report): ReportExport
    {
        return ReportExport::whereKey($report)->where('user_id', $request->user()->id)
            ->where('kind', $request->route('kind'))->firstOrFail();
    }

    private function routeName(Request $request, string $action): string
    {
        $prefix = $request->route('kind') === 'audit' ? 'audit.jobs.' : 'reports.shipment-jobs.';

        return $prefix.$action.'.export';
    }
}
