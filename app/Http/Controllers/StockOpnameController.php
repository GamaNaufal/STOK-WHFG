<?php

namespace App\Http\Controllers;

use App\Exports\StockOpnameExport;
use App\Exports\ReportSnapshot;
use App\Exports\StreamingWorkbook;
use App\Exports\StockOpnameWorkbookWriter;
use App\Models\StockOpnameAnnouncement;
use App\Models\StockOpnameSession;
use App\Services\StockOpnameService;
use App\Services\StockOpnamePartNumbers;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StockOpnameController extends Controller
{
    private function context(Request $request, ?StockOpnameSession $opname = null): array
    {
        $scope = $request->route('scope');
        abort_unless(in_array($scope, ['domestic', 'export'], true), 404);
        if ($opname) abort_unless($opname->scope === $scope, 404);
        $base = $scope === 'export' ? 'export.stock-opname' : 'stock-opname';
        $canManage = $request->user()->canAccess($scope === 'export' ? 'stock_opname_export_manage' : 'stock_opname_local_manage');
        return ['scope' => $scope, 'scopeLabel' => $scope === 'export' ? 'Ekspor' : 'Lokal', 'base' => $base, 'canManage' => $canManage];
    }

    public function index(Request $request, StockOpnameService $service)
    {
        $context = $this->context($request);
        $active = StockOpnameSession::where('active_scope', $context['scope'])->with(['starter', 'pendingResume'])->first();
        if ($active) $active = $service->resumeWhenDue($active)->loadMissing('starter');
        $announcement = $active ? null : StockOpnameAnnouncement::where('pending_scope', $context['scope'])->first();
        $history = StockOpnameSession::where('scope', $context['scope'])->where('status', 'completed')
            ->with(['starter', 'finisher'])->latest('id')->paginate(20);
        return response()->view('stock-opname.index', $context + [
            'active' => $active, 'history' => $history, 'announcement' => $announcement,
            'canStart' => $request->user()->canAccessRoute($context['base'].'.start'),
            'startToken' => (string) Str::uuid(),
            'activeSummary' => $active ? $service->summary($active) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function notices(Request $request)
    {
        $state = app(\App\Services\ReadCache::class)->remember('notices', 'state', fn () => $this->noticeState());
        foreach ($state['announcements'] as $index => $announcement) {
            $state['announcements'][$index]['announcedByCurrentUser'] = $announcement['author'] === $request->user()->id;
            unset($state['announcements'][$index]['author']);
        }
        $state['serverTime'] = now()->getTimestampMs();

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }

    private function noticeState(): array
    {
        // Read both scopes in one statement. At most one session and one timer per scope.
        $pending = StockOpnameAnnouncement::whereNotNull('pending_scope')
            ->selectRaw('id, scope, NULL AS status, NULL AS scan_revision, locks_at, announced_by, resume_session_id');
        $rows = StockOpnameSession::whereNotNull('active_scope')
            ->selectRaw('id, scope, status, scan_revision, NULL AS locks_at, NULL AS announced_by, NULL AS resume_session_id')
            ->toBase()->unionAll($pending->toBase())->get();
        $sessions = StockOpnameSession::hydrate($rows->whereNotNull('status')->sortBy('scope')->values()->all());
        $running = $sessions->where('status', 'active')->values();
        $announcements = StockOpnameAnnouncement::hydrate($rows->whereNull('status')->sortBy('locks_at')->values()->all());
        $startedAnnouncements = collect();
        if ($running->isNotEmpty()) {
            $latest = StockOpnameAnnouncement::whereNull('pending_scope')
                ->where(fn ($query) => $query->whereIn('stock_opname_session_id', $running->modelKeys())
                    ->orWhereIn('resume_session_id', $running->modelKeys()))
                ->groupByRaw('COALESCE(resume_session_id, stock_opname_session_id)')
                ->selectRaw('MAX(id) AS id');
            $startedAnnouncements = StockOpnameAnnouncement::whereIn('id', $latest)
                ->get(['id', 'stock_opname_session_id', 'resume_session_id'])
                ->keyBy(fn ($announcement) => $announcement->resume_session_id ?? $announcement->stock_opname_session_id);
        }

        return [
            'announcements' => $announcements->map(fn (StockOpnameAnnouncement $announcement) => [
                'id' => $announcement->id, 'scope' => $announcement->scope, 'label' => $announcement->scope_label,
                'locksAt' => $announcement->locks_at->getTimestampMs(),
                'resumeSessionId' => $announcement->resume_session_id === null ? null : (int) $announcement->resume_session_id,
                'author' => $announcement->announced_by,
            ])->all(),
            'activeSessions' => $running->map(fn (StockOpnameSession $session) => [
                'id' => $startedAnnouncements->get($session->id)?->id ?? 'session-'.$session->id,
                'scope' => $session->scope, 'label' => $session->scope_label,
            ]),
            'sessionStates' => $sessions->map(fn (StockOpnameSession $session) => [
                'id' => $session->id, 'scope' => $session->scope, 'status' => $session->status, 'revision' => $session->scan_revision,
            ]),
        ];
    }

    public function announce(Request $request, StockOpnameService $service)
    {
        $context = $this->context($request);
        $data = $request->validate(['delay_minutes' => 'required|integer|min:1|max:1440', 'request_token' => 'required|uuid']);
        $service->announce($context['scope'], (int) $data['delay_minutes'], $data['request_token'], $request->user());

        return redirect()->route($context['base'].'.index');
    }

    public function start(Request $request, StockOpnameService $service)
    {
        $context = $this->context($request);
        $data = $request->validate(['request_token' => 'required|uuid', 'announcement_id' => 'required|integer|min:1']);
        $session = $service->start($context['scope'], $data['request_token'], $request->user(), (int) $data['announcement_id']);
        return redirect()->route($context['base'].'.show', $session);
    }

    public function pause(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $data = $request->validate(['confirmed' => 'accepted', 'scan_revision' => 'required|integer|min:0']);
        $service->pause($opname, (int) $data['scan_revision'], $request->user());

        return redirect()->route($context['base'].'.show', $opname);
    }

    public function scheduleResume(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $data = $request->validate(['delay_minutes' => 'required|integer|min:1|max:1440', 'request_token' => 'required|uuid',
            'scan_revision' => 'required|integer|min:0']);
        $service->scheduleResume($opname, (int) $data['scan_revision'], (int) $data['delay_minutes'], $data['request_token'], $request->user());

        return redirect()->route($context['base'].'.show', $opname);
    }

    public function resume(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $data = $request->validate(['announcement_id' => 'required|integer|min:1']);
        $service->resumeNow($opname, (int) $data['announcement_id'], $request->user());

        return redirect()->route($context['base'].'.show', $opname);
    }

    private function details(Request $request, StockOpnameSession $opname, StockOpnameService $service): array
    {
        $data = $this->filters($request);
        $tab = $data['tab'] ?? ($opname->status === 'completed' ? 'missing' : 'scans');
        $search = trim($data['q'] ?? '');
        $scanTable = in_array($tab, ['scans', 'ng'], true);
        if ($scanTable) {
            $query = $opname->scans()->with('scanner')->when($tab === 'ng', fn ($q) => $q->where('outcome', 'ng'))
                ->when($search !== '', fn ($q) => $q->where('input', 'like', '%'.$search.'%'))->latest('id');
        } else {
            $query = $opname->items()->with('scanner')
                ->when($tab === 'missing', fn ($q) => $q->where('present', true)->whereNull('first_scanned_at'))
                ->when($tab === 'found', fn ($q) => $q->where('present', true)->whereNotNull('first_scanned_at'))
                ->when($tab === 'changes', fn ($q) => $q->where('change_kind', '!=', 'unchanged'))
                ->when($search !== '', fn ($q) => $q->where('box_number', 'like', '%'.$search.'%'))->orderBy('id');
        }
        $rows = $query->paginate(20)->appends(['tab' => $tab, 'q' => $search]);
        $partNumbers = app(StockOpnamePartNumbers::class);
        $partNumbers->primeSnapshots($rows->getCollection()->flatMap(fn ($row) => $scanTable
            ? [$row->snapshot] : [$row->initial_snapshot, $row->current_snapshot]));
        $usesCurrentPartMapping = false;
        foreach ($rows as $row) {
            $display = $partNumbers->present($scanTable ? $row->snapshot : $row->current_snapshot);
            $row->setAttribute('display_snapshot', $display);
            $usesCurrentPartMapping = $usesCurrentPartMapping || ($display['document_number_current_master'] ?? false);
        }
        return ['opname' => $opname, 'summary' => $service->summary($opname),
            'tab' => $tab, 'search' => $search, 'scanTable' => $scanTable, 'rows' => $rows,
            'usesCurrentPartMapping' => $usesCurrentPartMapping];
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'tab' => ['nullable', Rule::in(['scans', 'ng', 'missing', 'found', 'changes', 'all'])],
            'q' => 'nullable|string|max:100',
        ]);
    }

    public function show(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $opname = $service->resumeWhenDue($opname);
        $data = $context + $this->details($request, $opname, $service);
        if ($request->expectsJson()) return response()->json([
            'html' => view('stock-opname.results', $data)->render(), 'summary' => $data['summary'],
        ])->header('Cache-Control', 'private, no-store');
        $opname->load(['starter', 'finisher']);
        return response()->view('stock-opname.show', $data)->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, StockOpnameSession $opname, StockOpnameWorkbookWriter $writer): BinaryFileResponse
    {
        $this->context($request, $opname);
        abort_unless($opname->status === 'completed', 404);

        $opname->load(['starter', 'finisher']);
        $export = new StockOpnameExport($opname);
        $name = 'stock-opname-'.$opname->code.'.xlsx';
        $summary = $opname->summary;
        $scanCount = $summary['scans'] ?? $opname->scans()->count();
        $itemCount = $summary['tracked'] ?? $opname->items()->count();
        if (max($scanCount, $itemCount) > StreamingWorkbook::DATA_ROWS_PER_SHEET) {
            return ReportSnapshot::read(fn () => (new StreamingWorkbook)->download(
                array_map(fn ($sheet) => $sheet->stream(), $export->sheets()), $name,
            ));
        }
        $file = $writer->write($export);

        $response = response()->download($file->getLocalPath(), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function scan(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $rules = ['box_number' => 'required|string|max:256', 'request_token' => 'required|uuid'];
        $batch = $request->expectsJson() && $request->has('scans');
        $rules = $batch ? [
            'scans' => 'required|array|list|max:'.StockOpnameService::SCAN_BATCH_SIZE,
            'scans.*.box_number' => $rules['box_number'],
            'scans.*.request_token' => $rules['request_token'].'|distinct',
        ] : $rules;
        $data = $request->validate($rules + ['scan_revision' => 'sometimes|integer|min:0']);
        $revision = (int) ($data['scan_revision'] ?? 0);
        $this->filters($request);
        $service->resumeWhenDue($opname);
        $batchResult = [];
        if ($batch) {
            $scans = $service->scanBatch($opname->id, $data['scans'], $request->user(), $revision);
            $scan = end($scans);
            $counts = array_count_values(array_column($scans, 'outcome'));
            $batchResult = ['batch_ng' => $counts['ng'] ?? 0, 'batch_duplicates' => $counts['duplicate'] ?? 0];
        } else {
            $scan = $service->scan($opname->id, trim($data['box_number']), $data['request_token'], $request->user(), $revision);
        }
        if (!$request->expectsJson()) return redirect()->route($context['base'].'.show', $opname)
            ->with('success', $scan->input.' · '.$scan->reason);
        $details = $this->details($request, $opname->fresh(), $service);
        return response()->json([
            'outcome' => $scan->outcome, 'box_number' => $scan->input, 'message' => $scan->reason,
            'snapshot' => app(StockOpnamePartNumbers::class)->present($scan->snapshot), 'summary' => $details['summary'],
            'html' => view('stock-opname.results', $context + $details)->render(),
        ] + $batchResult)->header('Cache-Control', 'private, no-store');
    }

    public function refresh(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $service->refresh($opname->id);
        return redirect()->route($context['base'].'.show', ['opname' => $opname->id, 'tab' => 'changes']);
    }

    public function finish(Request $request, StockOpnameSession $opname, StockOpnameService $service)
    {
        $context = $this->context($request, $opname);
        $data = $request->validate(['confirmed' => 'accepted', 'scan_revision' => 'sometimes|integer|min:0']);
        $service->finish($opname->id, $request->user(), (int) ($data['scan_revision'] ?? 0));
        return redirect()->route($context['base'].'.show', $opname);
    }
}
