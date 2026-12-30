<?php

namespace App\Http\Controllers;

use App\Models\ExportPlannedPallet;
use App\Models\ExportReceivingBatch;
use App\Models\ExportReceivingBatchItem;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\ExportStockPallet;
use App\Services\ExportPlacementGuideService;
use App\Services\ExportPickingService;
use App\Services\ExportReceivingTransactionService;
use App\Services\ExportStockViewService;
use Illuminate\Http\Request;

class ExportReceivingTransactionController extends Controller
{
    public function show(ExportReceivingBatch $batch, ExportReceivingTransactionService $service, ExportStockViewService $view)
    {
        abort_unless($batch->status === 'processed', 404);
        $batch->load('creator');

        $boxes = $service->batchBoxes($batch);
        $receivedDates = array_filter([$boxes->first()?->first_received_at->format('d/m/Y'), $boxes->last()?->first_received_at->format('d/m/Y')]);

        return $this->detail($boxes, [
            'code' => $service::code('batch', $batch->id), 'received_at' => $batch->processed_at ?? $batch->created_at,
            'box_received_dates' => implode(' – ', array_unique($receivedDates)),
            'operator' => $batch->creator?->name ?? 'Operator',
            'print_url' => route('export.receiving.transactions.print', $batch),
            'detail_url' => route('export.receiving.transactions.show', $batch),
        ], $view, $batch);
    }

    public function legacy(ExportStockBox $stockBox, ExportStockViewService $view)
    {
        abort_if(ExportReceivingBatchItem::where('export_stock_box_id', $stockBox->id)->exists(), 404);
        $stockBox->load([...$view::RELATIONS, 'receiver']);

        return $this->detail(collect([$stockBox]), [
            'code' => ExportReceivingTransactionService::code('legacy', $stockBox->id),
            'received_at' => $stockBox->first_received_at, 'operator' => $stockBox->receiver?->name ?? 'Operator',
            'print_url' => route('export.receiving.transactions.legacy-print', $stockBox),
            'detail_url' => route('export.receiving.transactions.legacy', $stockBox),
        ], $view, null, $stockBox->id);
    }

    public function recommendation(ExportStockAllocationNotice $notice, ExportPlannedPallet $pallet, ExportReceivingTransactionService $service, ExportStockViewService $view)
    {
        $inSchedule = request()->routeIs('export.fulfillment.placement.*');
        abort_if($inSchedule && (! auth()->user()->canAccess('export_stock_input') || ! auth()->user()->canAccess('export_fulfillment')), 403);
        $boxes = $service->recommendationBoxes($notice, $pallet);
        abort_if($boxes->isEmpty(), 404, 'Rekomendasi tidak lagi aktif. Periksa antrean terbaru.');
        $notice->load('palletPlan.deliveryPlan');
        $parameters = ['notice' => $notice->id, 'pallet' => $pallet->id];
        $picking = app(ExportPickingService::class);
        $rows = $notice->acknowledged_at ? $picking->rows($pallet->id, $notice->id, recommendationsOnly: true) : collect();
        $sources = $rows->groupBy(fn ($row) => $row->stockBox->current_pallet_id)->map(function ($rows) {
            $source = $rows->first()->stockBox->currentPallet;

            return ['number' => $source->number, 'location' => $source->location_code,
                'count' => $rows->count(), 'scans' => $rows->where('requires_scan', true)->count()];
        });
        $waiting = $notice->automatic_preparation && $pallet->items()->withCount('fulfillmentBoxes')->get()
            ->contains(fn ($item) => $item->fulfillment_boxes_count !== $item->box_quantity);

        return $this->detail($boxes, [
            'code' => $service::code('recommendation', $notice->id, $pallet->id),
            'received_at' => $notice->acknowledged_at ?? $notice->created_at,
            'operator' => \App\Models\User::find($notice->acknowledged_by ?? $notice->created_by)?->name ?? 'Operator',
            'notice_id' => $notice->id, 'pallet_id' => $pallet->id,
            'print_url' => $waiting ? null : route($inSchedule ? 'export.fulfillment.placement.print' : 'export.receiving.transactions.recommendation-print', $parameters),
            'waiting_stock' => $waiting,
            'detail_url' => route($inSchedule ? 'export.fulfillment.placement.show' : 'export.receiving.transactions.recommendation', $parameters),
            'start_route' => $inSchedule ? 'export.fulfillment.placement.start' : 'export.receiving.transactions.start-picking',
            'in_schedule' => $inSchedule,
            'delivery' => $notice->palletPlan->deliveryPlan,
            'automatic_preparation' => $notice->automatic_preparation,
            'sources' => $sources,
            'picking_fingerprint' => $rows->isNotEmpty() ? $picking->startFingerprint($rows) : null,
            'picking_start_needed' => $rows->contains(fn ($row) => ! $row->picking_started_at && ($notice->automatic_preparation || ! $row->picking_ready)),
        ], $view, null);
    }

    public function previousDeliveryPlacement(ExportPlannedPallet $pallet, ExportReceivingTransactionService $service, ExportStockViewService $view)
    {
        abort_unless(auth()->user()->canAccess('export_stock_input'), 403);
        $pallet->load('palletPlan.deliveryPlan');
        $delivery = $pallet->palletPlan->deliveryPlan;
        abort_unless($delivery && $pallet->isConfirmedFor($delivery), 404);
        $boxes = $service->previousDeliveryBoxes($pallet)->with($view::RELATIONS)->orderBy('first_received_at')->orderBy('id')->get();
        abort_if($boxes->isEmpty(), 404);

        return $this->detail($boxes, [
            'code' => $delivery->plan_code.' · Pallet '.$pallet->position,
            'received_at' => $boxes->first()->fulfillment->reserved_at,
            'operator' => null, 'delivery' => $delivery, 'legacy_delivery_pallet' => $pallet->id,
            'print_url' => route('export.fulfillment.placement-legacy-print', $pallet),
        ], $view, null);
    }

    public function startPicking(Request $request, ExportStockAllocationNotice $notice, ExportPlannedPallet $pallet, ExportPickingService $picking)
    {
        $inSchedule = $request->routeIs('export.fulfillment.placement.start');
        abort_if($inSchedule && ! $request->user()->canAccess('export_fulfillment'), 403);
        abort_unless((int) $notice->export_pallet_plan_id === (int) $pallet->export_pallet_plan_id, 404);
        $data = $request->validate(['fingerprint' => 'required|string|size:64']);
        $picking->start($pallet->id, $notice->id, $data['fingerprint'], $request->user());

        return redirect()->route($inSchedule ? 'export.fulfillment.placement.show' : 'export.receiving.transactions.recommendation', [$notice, $pallet]);
    }

    private function detail($boxes, array $receipt, ExportStockViewService $view, ?ExportReceivingBatch $batch, ?int $returnBox = null)
    {
        $receiptOnly = empty($receipt['delivery']);
        if ($receiptOnly) {
            foreach ($boxes as $box) {
                if ($box->state !== 'received') {
                    $box->setRelation('fulfillment', null);
                }
            }
        }
        $groups = $view->groups($boxes, $receiptOnly);
        $receipt['total'] = $boxes->count();
        $receipt['pending'] = $groups->sum(fn ($group) => $group['pending']->count());
        $receipt['redirected'] = $groups->sum(fn ($group) => $group['redirected']->count());
        $receipt['qa'] = $groups->sum(fn ($group) => $group['qa']->count());
        $receipt['placed'] = $receipt['total'] - $receipt['pending'] - $receipt['redirected'] - $receipt['qa'];
        $needsChoices = $groups->contains(fn ($group) => ! $group['planned'] && $group['actionable']->isNotEmpty());
        $choices = $needsChoices ? $view->choices() : ['pallets' => collect(), 'locations' => collect()];
        $groups = $view->recommendSpareLocations($groups, $choices['pallets']);

        return view('export.receiving.transaction', compact('batch', 'groups', 'receipt', 'returnBox') + $choices);
    }

    public function printBatch(Request $request, ExportReceivingBatch $batch, ExportReceivingTransactionService $service, ExportStockViewService $view, ExportPlacementGuideService $guide)
    {
        return $this->printGuide($request, $this->show($batch, $service, $view)->getData(), $guide);
    }

    public function printLegacy(Request $request, ExportStockBox $stockBox, ExportStockViewService $view, ExportPlacementGuideService $guide)
    {
        return $this->printGuide($request, $this->legacy($stockBox, $view)->getData(), $guide);
    }

    public function printRecommendation(Request $request, ExportStockAllocationNotice $notice, ExportPlannedPallet $pallet, ExportReceivingTransactionService $service, ExportStockViewService $view, ExportPlacementGuideService $guide)
    {
        $data = $this->recommendation($notice, $pallet, $service, $view)->getData();
        abort_if(!empty($data['receipt']['waiting_stock']), 409, 'Tunggu stok lengkap sebelum mencetak panduan.');
        return $this->printGuide($request, $data, $guide);
    }

    public function printPreviousDeliveryPlacement(Request $request, ExportPlannedPallet $pallet, ExportReceivingTransactionService $service, ExportStockViewService $view, ExportPlacementGuideService $guide)
    {
        abort_unless($request->user()->canAccess('export_fulfillment'), 403);

        return $this->printGuide($request, $this->previousDeliveryPlacement($pallet, $service, $view)->getData(), $guide);
    }

    private function printGuide(Request $request, array $data, ExportPlacementGuideService $guide)
    {
        $input = $request->validate(['spare_destination' => ['nullable', 'string', 'regex:/^(pallet|location):[1-9][0-9]*$/'],
            'spare_placements_json' => 'nullable|string|max:1048576']);
        $assignments = [];
        if (isset($input['spare_placements_json'])) {
            try {
                $rows = json_decode($input['spare_placements_json'], true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw \Illuminate\Validation\ValidationException::withMessages(['spare_placements' => 'Pembagian tujuan cetak tidak dapat dibaca.']);
            }
            $validated = validator(['spare_placements' => $rows], [
                'spare_placements' => 'required|array|list|max:1000', 'spare_placements.*.id' => 'required|integer|min:1|distinct',
                'spare_placements.*.destination' => ['present', 'nullable', 'string', 'regex:/^(pallet|location):[1-9][0-9]*$/'],
                'spare_placements.*.box_limit' => ExportStockPallet::BOX_LIMIT_RULE,
            ])->validate();
            $assignments = $validated['spare_placements'];
            $allowed = $data['groups']->filter(fn ($group) => ! $group['planned'])->flatMap(fn ($group) => $group['pending'])->pluck('id');
            if (collect($assignments)->contains(fn ($row) => ! $allowed->contains((int) $row['id']))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['spare_placements' => 'Pembagian cetak hanya boleh memuat box cadangan yang masih menunggu pada transaksi ini. Muat ulang instruksi terbaru.']);
            }
        }

        return response()->view('export.receiving.print-guide', $data + $guide->prepare($data, $input['spare_destination'] ?? null, $assignments))
            ->header('Cache-Control', 'private, no-store');
    }
}
