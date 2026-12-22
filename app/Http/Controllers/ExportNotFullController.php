<?php

namespace App\Http\Controllers;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportNotFullRequest;
use App\Models\PartSetting;
use App\Services\ExportNotFullService;
use Illuminate\Http\Request;

class ExportNotFullController extends Controller
{
    public function index(Request $request, bool $approval = false)
    {
        $service = app(ExportNotFullService::class);
        abort_unless($approval ? $service->canDecide($request->user()) : $service->canSubmit($request->user()), 403);

        $requests = ExportNotFullRequest::with('delivery')
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')->paginate(20)->withQueryString();
        $deliveries = $pallets = $parts = collect();
        $delivery = null;
        if (! $approval) {
            $deliveries = ExportDeliveryPlan::where('status', 'draft')->whereDoesntHave('pendingRevision')
                ->whereHas('palletPlan', fn ($plan) => $plan->whereIn('id', $service->availablePallets()->select('export_pallet_plan_id')))
                ->with('palletPlan')->orderBy('delivery_deadline')->orderBy('plan_code')->get();
            $delivery = $deliveries->find((int) $request->old('delivery_id', $request->integer('delivery_id')));
            if ($delivery) {
                $delivery->load('items');
                $pallets = $service->availablePallets()->where('export_pallet_plan_id', $delivery->palletPlan->id)
                    ->with('items')->orderBy('position')->get();
                $parts = PartSetting::orderBy('part_number')->get(['id', 'part_number', 'qty_box']);
            }
        }

        return view('export.not-full.index', compact('requests', 'approval', 'deliveries', 'delivery', 'pallets', 'parts'));
    }

    public function store(Request $request, ExportNotFullService $service)
    {
        abort_unless($service->canSubmit($request->user()), 403);
        $data = $request->validate([
            'delivery_id' => 'required|integer|min:1',
            'pallet_id' => 'required|integer|min:1',
            'request_type' => 'required|in:supplement,additional',
            'part_number' => 'required|string|max:100',
            'box_number' => ['required', 'string', 'regex:/^[0-9]{8}$/D'],
            'pcs_quantity' => 'required|integer|min:1|max:4294967295',
            'notes' => 'required|string|min:3|max:1000',
            'mode' => 'prohibited',
            'source_box_id' => 'prohibited',
        ]);
        $record = $service->submit($data, $request->user());

        return redirect()->route('box-not-full.export.show', $record)->with('success', 'Box Not Full berhasil diajukan untuk persetujuan.');
    }

    public function show(Request $request, ExportNotFullRequest $exportRequest, ExportNotFullService $service)
    {
        $canSubmit = $service->canSubmit($request->user());
        $canDecide = $service->canDecide($request->user());
        abort_unless($canSubmit || $canDecide, 403);
        $record = $exportRequest->load(['delivery', 'requester', 'approver', 'stockBox']);

        return view('export.not-full.show', compact('record', 'canSubmit', 'canDecide'));
    }

    public function approve(Request $request, ExportNotFullRequest $exportRequest, ExportNotFullService $service)
    {
        abort_unless($service->canDecide($request->user()), 403);
        $data = $request->validate(['revision' => 'required|integer|min:1', 'physical_confirmed' => 'required|accepted']);
        $service->approve($exportRequest->id, $data, $request->user());

        return back()->with('success', 'Box Not Full disetujui dan dicatat pada pallet RD.');
    }

    public function reject(Request $request, ExportNotFullRequest $exportRequest, ExportNotFullService $service)
    {
        abort_unless($service->canDecide($request->user()), 403);
        $data = $request->validate(['revision' => 'required|integer|min:1', 'reason' => 'required|string|min:3|max:1000']);
        $service->reject($exportRequest->id, $data, $request->user());

        return back()->with('success', 'Pengajuan Box Not Full ditolak.');
    }
}
