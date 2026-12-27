<?php

namespace App\Http\Controllers;

use App\Exports\AuditTrailExport;
use App\Exports\ReportSnapshot;
use App\Exports\StreamingWorkbook;
use App\Models\AuditLog;
use App\Models\StockOpnameSession;
use App\Models\User;
use App\Services\AuditReadIndex;
use App\Services\AuditTrailActivities;
use App\Support\AuditLogPresenter;
use App\Support\AuditCatalog;
use App\Support\AuditPickingReview;
use Illuminate\Database\Eloquent\Collection;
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

        app(AuditReadIndex::class)->repairRecentChanges();
        $auditLogs = ReportSnapshot::read(fn () => $activities->paginate($filters));
        $summary = $request->boolean('with_support') ? $activities->summary($filters) : null;
        $users = $this->users($filters, $request->boolean('with_support'));

        return view('supervisor.audit.index', compact('auditLogs', 'filters', 'summary', 'users'));
    }

    public function support(Request $request, string $component, AuditTrailActivities $activities)
    {
        abort_unless($request->user()->canAccess('audit'), 403);
        $filters = $this->filters($request);
        $data = $component === 'summary'
            ? ['summary' => $activities->summary($filters)]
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

        [$log, $entries, $related] = ReportSnapshot::read(function () use ($log, $activities) {
            $record = AuditLog::findOrFail($log);

            $members = $activities->members($record);
            return [$record, $members, $activities->related($record, $members)];
        });
        $detail = AuditLogPresenter::presentActivity($log, $entries);
        $subject = $entries->firstWhere('type', 'stock_withdrawal') ?? $log;
        $start = $related->first(fn ($entry) => $entry->type === 'delivery_pick' && $entry->action === 'started'
            && $entry->id < $subject->id);
        $review = AuditPickingReview::for($subject, $start);
        if ($review) {
            $detail['tables'] = array_merge($review['tables'], $detail['tables']);
        }
        $filters = $request->only('q', 'start_date', 'end_date', 'scope', 'process', 'event', 'type', 'action', 'user_id', 'quick_filter', 'page');

        $opnameUrl = null;
        if ($log->model === 'StockOpnameSession' && $log->action === 'completed' && $log->model_id) {
            $scope = AuditCatalog::scope($log);
            $route = $scope === 'export' ? 'export.stock-opname.show' : 'stock-opname.show';
            if ($request->user()->canAccessRoute($route) && StockOpnameSession::whereKey($log->model_id)
                ->where('scope', $scope)->where('status', 'completed')->exists()) {
                $opnameUrl = route($route, ['opname' => $log->model_id, 'tab' => 'scans']);
            }
        }

        return view('supervisor.audit.activity', compact('log', 'entries', 'detail', 'filters', 'review', 'related', 'opnameUrl'));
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
        $keys = ['q', 'start_date', 'end_date', 'type', 'action', 'user_id', 'quick_filter', 'scope', 'process', 'event'];
        $filters = array_fill_keys($keys, null);
        foreach ($request->only($keys) as $key => $value) {
            $filters[$key] = is_scalar($value) ? $value : null;
        }
        $filters['q'] = mb_substr(trim((string) $filters['q']), 0, 160);
        if (! isset(AuditCatalog::SCOPES[$filters['scope']])) {
            $filters['scope'] = null;
        }
        if (! isset(AuditCatalog::PROCESSES[$filters['process']])) {
            $filters['process'] = null;
        }
        if (! isset(AuditCatalog::options()[$filters['process']][$filters['event']])) {
            $filters['event'] = null;
        }

        if ($filters['quick_filter'] === 'box_edit') {
            $filters['type'] = 'other';
            $filters['action'] = 'box_updated_by_admin_warehouse';
        } elseif ($filters['quick_filter'] === 'stock_delete') {
            $filters['type'] = 'other';
        }

        return $filters;
    }
}
