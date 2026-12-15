<?php

namespace App\Http\Controllers;

use App\Exports\AuditTrailExport;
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

        $auditLogs = $activities->paginate($filters);
        $summary = $activities->summary($request->only('start_date', 'end_date'));

        // Get all users untuk dropdown
        $users = User::orderBy('name')->get();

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

        if ($filters['q'] !== '') {
            $query = $activities->searchExport($filters);
        } else {
            // Exports without a keyword retain the selection of individual audit records.
            $query = AuditLog::query();
            foreach (['type', 'action', 'user_id'] as $column) {
                if (! empty($filters[$column])) {
                    $query->where($column, $filters[$column]);
                }
            }
            if (! empty($filters['start_date'])) {
                $query->where('created_at', '>=', $filters['start_date'].' 00:00:00');
            }
            if (! empty($filters['end_date'])) {
                $query->where('created_at', '<=', $filters['end_date'].' 23:59:59');
            }
        }

        $auditLogs = $query->with('user')->orderBy('created_at', 'desc')->get();

        // Export ke Excel
        $fileName = 'audit-trail-'.now()->format('Y-m-d-H-i-s').'.xlsx';

        return (new AuditTrailExport($auditLogs))->download($fileName);
    }

    private function filters(Request $request): array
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
