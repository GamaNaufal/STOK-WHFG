<?php

namespace App\Http\Controllers;

use App\Exports\AuditTrailExport;
use App\Exports\ReportSnapshot;
use App\Exports\StreamingWorkbook;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditReadIndex;
use App\Services\AuditTrailActivities;
use App\Support\AuditLogPresenter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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

        app(AuditReadIndex::class)->repairRecentChanges();
        $auditLogs = ReportSnapshot::read(fn () => $activities->paginate($filters));
        $summary = $request->boolean('with_support') ? $activities->summary(Arr::only($filters, ['start_date', 'end_date'])) : null;
        $users = $this->users($filters, $request->boolean('with_support'));

        return view('supervisor.audit.index', compact('auditLogs', 'filters', 'summary', 'users'));
    }

    public function support(Request $request, string $component, AuditTrailActivities $activities)
    {
        abort_unless($request->user()->canAccess('audit'), 403);
        $filters = $this->filters($request);
        $data = $component === 'summary'
            ? ['summary' => $activities->summary(Arr::only($filters, ['start_date', 'end_date']))]
            : ['users' => $this->users($filters, true), 'filters' => $filters, 'id' => 'audit-user', 'placeholder' => 'Semua petugas'];

        return response()->json(['html' => view($component === 'summary' ? 'supervisor.audit.summary' : 'shared.partials.report-operators', $data)->render()])
            ->header('Cache-Control', 'private, no-store');
    }

    private function users(array $filters, bool $all): Collection
    {
        if ($all) {
            return User::orderBy('name')->get(['id', 'name']);
        }

        return ctype_digit((string) $filters['user_id'])
            ? User::query()->whereKey($filters['user_id'])->get(['id', 'name'])
            : new Collection;
    }

    public function show(Request $request, string $log, AuditTrailActivities $activities)
    {
        abort_unless($request->user()->canAccess('audit'), 403);

        [$log, $entries] = ReportSnapshot::read(function () use ($log, $activities) {
            $record = AuditLog::findOrFail($log);

            return [$record, $activities->members($record)];
        });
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
