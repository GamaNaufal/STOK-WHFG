<?php

namespace App\Http\Controllers;

use App\Exports\AuditTrailExport;
use App\Exports\ReportSnapshot;
use App\Exports\StreamingWorkbook;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditTrailActivities;
use App\Support\AuditLogPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuditController extends Controller
{
    public function index(Request $request, AuditTrailActivities $activities)
    {
        $user = Auth::user();
        if (! $user->canAccess('audit')) {
            return redirect()->route('dashboard')->with('error', 'Unauthorized.');
        }

        $filters = $this->filters($request);

        $dateOnly = $filters['q'] === '' && ! $filters['type'] && ! $filters['action'] && ! $filters['user_id'];
        [$auditLogs, $summary] = ReportSnapshot::read(function () use ($activities, $filters, $dateOnly) {
            $summary = $activities->summary(array_intersect_key($filters, array_flip(['start_date', 'end_date'])));

            return [$activities->paginate($filters, knownTotal: $dateOnly ? $summary['total_actions'] : null), $summary];
        });

        // Get all users untuk dropdown
        $users = User::orderBy('name')->get(['id', 'name']);

        return view('supervisor.audit.index', compact('auditLogs', 'filters', 'summary', 'users'));
    }

    public function show(Request $request, string $log, AuditTrailActivities $activities)
    {
        abort_unless($request->user()->canAccess('audit'), 403);

        $log = AuditLog::findOrFail($log);
        $entries = $activities->members($log);
        $detail = AuditLogPresenter::presentActivity($log, $entries);
        $filters = $request->only('q', 'start_date', 'end_date', 'type', 'action', 'user_id', 'quick_filter', 'page');

        return view('supervisor.audit.activity', compact('log', 'entries', 'detail', 'filters'));
    }

    public function export(Request $request, AuditTrailActivities $activities)
    {
        $user = Auth::user();
        if (! $user->canAccess('audit')) {
            return redirect()->route('dashboard')->with('error', 'Unauthorized.');
        }

        $filters = $this->filters($request);

        $fileName = 'audit-trail-'.now()->format('Y-m-d-H-i-s').'.xlsx';
        $sheet = (new AuditTrailExport)->stream($activities->exportQuery($filters), $filters['q'] !== '');

        return ReportSnapshot::read(fn () => (new StreamingWorkbook)->download([$sheet], $fileName));
    }

    public function filters(Request $request): array
    {
        $keys = ['q', 'start_date', 'end_date', 'type', 'action', 'user_id', 'quick_filter'];
        $filters = array_fill_keys($keys, null);
        foreach ($request->only($keys) as $key => $value) {
            $filters[$key] = is_scalar($value) ? $value : null;
        }
        $filters['q'] = mb_substr(trim((string) $filters['q']), 0, 160);

        if ($filters['quick_filter'] === 'box_edit') {
            $filters['type'] = 'other';
            $filters['action'] = 'box_updated_by_admin_warehouse';
        } elseif ($filters['quick_filter'] === 'stock_delete') {
            $filters['type'] = 'other';
        }

        return $filters;
    }
}
