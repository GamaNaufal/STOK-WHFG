<?php

namespace App\Http\Controllers;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportMasterLocation;
use App\Models\ExportPlannedPallet;
use App\Services\ExportPalletPlanningService;
use App\Services\ExportPalletReturnService;
use App\Services\ExportStockAllocationNoticeService;
use App\Models\ExportStockAllocationNotice;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ExportPalletPlanController extends Controller
{
    public function index(Request $request)
    {
        $search = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $sort = in_array($request->query('sort'), ['newest', 'oldest'], true) ? $request->query('sort') : 'newest';
        $direction = $sort === 'oldest' ? 'asc' : 'desc';
        $deliveries = ExportDeliveryPlan::with(['palletPlan' => fn ($plan) => $plan->withCount([
            'pallets', 'pallets as confirmed_count' => fn ($pallets) => $pallets->whereNotNull('confirmed_at'),
        ])])->when($search !== '', fn ($query) => $query
            ->where(fn ($q) => $q->where('customer_name', 'like', '%'.$search.'%')->orWhere('plan_code', 'like', '%'.$search.'%')))
            ->orderBy('created_at', $direction)->orderBy('id', $direction)->paginate(15)->withQueryString();
        return view('export.pallet-plans.index', compact('deliveries', 'search', 'sort'));
    }

    private function context(ExportDeliveryPlan $delivery, ExportPalletPlanningService $service): array
    {
        $delivery->load('items', 'pendingRevision', 'palletPlan.pallets.items', 'palletPlan.reservations', 'palletPlan.finalizedBy');
        $planning = $delivery->palletPlan;
        $printReady = $planning?->isFinalFor($delivery) ?? false;
        $canPrintPallets = !$delivery->pendingRevision && $delivery->status !== 'cancelled'
            && request()->user()->canAccess('export_pallet_print');
        $rows = $service->rows($planning);
        $pendingReturns = app(ExportPalletReturnService::class)->pending($delivery->id);
        $revisionRows = $planning?->pallets->where('revision_open', true)->pluck('id')->all() ?? [];
        $verifying = $planning?->pallets()->whereHas('fulfillmentBoxes', fn ($boxes) => $boxes->verificationActive())->pluck('id')->flip() ?? collect();
        $confirmation = [];
        $palletPrintLinks = [];
        foreach ($planning?->pallets ?? [] as $index => $pallet) {
            $confirmed = $pallet->isConfirmedFor($delivery, $planning);
            if ($confirmed) {
                $confirmation[$pallet->id] = [
                    'verifying' => $verifying->has($pallet->id),
                    'unconfirm' => request()->user()->canAccess('export_pallet_reopen')
                        ? route('export.pallet-plans.unconfirm', [$delivery, $pallet]) : null,
                    'revise' => ! $delivery->pendingRevision && request()->user()->canAccess('export_fulfillment_revise')
                        ? route('export.pallet-plans.revise', [$delivery, $pallet]) : null,
                ];
            }
            if ($canPrintPallets && ($printReady || $confirmed)) {
                $palletPrintLinks[$pallet->id] = [
                    'url' => route('export.pallet-plans.print-pallet', [$delivery, $pallet]),
                    'number' => $index + 1,
                ];
            }
        }
        $catalog = \App\Services\ExportBoxRequirements::catalog($delivery);
        foreach ($planning?->pallets ?? [] as $pallet) {
            foreach ($pallet->items as $item) {
                $key = \App\Services\ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box);
                if (!$catalog->has($key)) $catalog->put($key, ['key' => $key,
                    'part_setting_id' => $item->part_setting_id, 'part_number' => $item->part_number,
                    'pcs_per_box' => $item->pcs_per_box, 'required' => 0,
                ]);
            }
        }
        $summary = $service->requirements($delivery, $rows);
        foreach ($summary as &$row) $row['part_number'] = $catalog->get($row['key'])['part_number'] ?? $row['part_number'];
        unset($row);
        $locations = ExportMasterLocation::with('reservation')->withExists(['stockLocations', 'stockPallet'])->orderBy('code')->get()->map(fn ($loc) => [
            'id' => $loc->id, 'code' => $loc->code,
            'blocked' => $loc->is_occupied || $loc->current_pallet_id || $loc->stock_locations_exists || $loc->stock_pallet_exists
                || ($loc->reservation && $loc->reservation->export_pallet_plan_id !== $planning?->id),
            'reserved' => (bool) $loc->reservation,
        ])->all();
        return compact('delivery', 'planning', 'rows', 'summary', 'locations', 'confirmation', 'printReady', 'palletPrintLinks', 'pendingReturns', 'revisionRows')
            + ['catalog' => $catalog->values()->all()];
    }

    public function show(ExportDeliveryPlan $deliveryPlan, ExportPalletPlanningService $service)
    {
        if (!$deliveryPlan->palletPlan()->exists()) return redirect()->route('export.pallet-plans.edit', $deliveryPlan);
        $deliveryPlan->load('pendingRevision');
        $data = $this->context($deliveryPlan, $service);
        $stockNotice = ExportStockAllocationNotice::where('export_pallet_plan_id', $data['planning']->id)
            ->where('automatic_preparation', false)
            ->orderByDesc('plan_revision')->first();
        $stockReviewRequired = $stockNotice && ($data['printReady'] || $data['confirmation'])
            && $stockNotice->plan_revision === $data['planning']->revision && !$stockNotice->acknowledged_at;
        $stockReviewOpen = $stockNotice && ($stockReviewRequired || request()->boolean('review_stock') || request()->has('stock_page'));
        // Preload the modal so reviewing allocations requires no request/navigation.
        $stockAssignments = $stockNotice ? $stockNotice->boxes()->with(['stockBox.currentPallet.plannedPallet', 'plannedItem.pallet'])
            ->orderBy('first_received_at')->orderBy('export_stock_box_id')->paginate(100, ['*'], 'stock_page')
            ->withQueryString()->fragment('stock-allocation-modal') : null;
        return view('export.pallet-plans.show', $data + compact('stockNotice', 'stockAssignments', 'stockReviewRequired', 'stockReviewOpen'));
    }

    public function acknowledgeStock(Request $request, ExportDeliveryPlan $deliveryPlan, ExportStockAllocationNotice $notice, ExportStockAllocationNoticeService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->acknowledge($deliveryPlan->id, $notice->id, (int) $data['revision'], $request->user());
        $message = 'Tinjauan stok FIFO selesai. Buka Antrean Penempatan di Delivery Schedule Ekspor.';
        if ($request->expectsJson()) return response()->json(['message' => $message]);
        return redirect()->route('export.pallet-plans.show', $deliveryPlan)->with('success', $message);
    }

    public function edit(ExportDeliveryPlan $deliveryPlan, ExportPalletPlanningService $service)
    {
        if ($deliveryPlan->palletPlan?->status === 'final') return redirect()->route('export.pallet-plans.show', $deliveryPlan);
        return view('export.pallet-plans.form', $this->context($deliveryPlan, $service));
    }

    public function update(Request $request, ExportDeliveryPlan $deliveryPlan, ExportPalletPlanningService $service)
    {
        if ($request->has('pallets_json')) {
            $request->validate(['pallets_json' => 'required|string|max:1048576']);
            try { $rows = json_decode($request->pallets_json, true, 16, JSON_THROW_ON_ERROR); }
            catch (\JsonException $e) { throw ValidationException::withMessages(['pallets' => 'Susunan pallet tidak dapat dibaca. Periksa dan coba lagi.']); }
            $request->merge(['pallets' => $rows]);
        }
        $data = $request->validate([
            'action' => 'required|in:draft,revision_draft,finalize,confirm,confirm_all', 'revision' => 'required|integer|min:0',
            'selected' => 'required_if:action,confirm|nullable|integer|min:1|max:500',
            'keep_positions' => 'sometimes|boolean',
            'delivery_revision' => 'required|integer|min:1', 'pallets' => 'required|array|list|min:1|max:500',
            'pallets.*.id' => 'nullable|integer|min:1', 'pallets.*.master_location_id' => 'nullable|integer|min:1',
            'pallets.*.items' => 'present|array|list|max:500',
            'pallets.*.items.*.part_setting_id' => 'required|integer|min:1',
            'pallets.*.items.*.pcs_per_box' => 'nullable|integer|min:1|max:4294967295',
            'pallets.*.items.*.box_quantity' => 'required|integer|min:1|max:4294967295',
        ]);
        $plan = $service->save($deliveryPlan->id, $data, $request->user());
        if ($data['action'] === 'confirm') {
            $position = $plan->pallets->values()->get((int) $data['selected'] - 1)?->position;
            return redirect()->route('export.pallet-plans.edit', [$deliveryPlan, 'active' => $position])
                ->with('success', 'Pallet dikonfirmasi. Persiapan masuk antrean saat stok lengkap.');
        }
        if (in_array($data['action'], ['draft', 'revision_draft'], true) && app(ExportPalletReturnService::class)->pending($deliveryPlan->id)) {
            return redirect()->route('export.pallet-plans.show', $deliveryPlan)
                ->with('success', 'Draft revisi disimpan. Box yang dikurangi masuk antrean pengembalian RD.');
        }
        return redirect()->route('export.pallet-plans.show', $deliveryPlan)->with('success',
            in_array($data['action'], ['draft', 'revision_draft'], true) ? 'Draft perencanaan pallet berhasil disimpan.' : 'Perencanaan final. Seluruh lokasi pallet sudah direservasi.');
    }

    public function unconfirm(Request $request, ExportDeliveryPlan $deliveryPlan, ExportPlannedPallet $pallet, ExportPalletPlanningService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $queued = $service->unconfirm($deliveryPlan->id, $pallet->id, (int) $data['revision'], $request->user());

        return redirect()->route('export.pallet-plans.edit', [$deliveryPlan, 'active' => $pallet->position])
            ->with('success', $queued ? 'Konfirmasi pallet dibatalkan. Box masuk antrean pengembalian RD.' : 'Konfirmasi pallet dibatalkan. Isi dan lokasi dapat disunting kembali.');
    }

    public function revise(Request $request, ExportDeliveryPlan $deliveryPlan, ExportPlannedPallet $pallet, ExportPalletPlanningService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->unconfirm($deliveryPlan->id, $pallet->id, (int) $data['revision'], $request->user(), revise: true);

        return redirect()->route('export.pallet-plans.edit', [$deliveryPlan, 'active' => $pallet->position])
            ->with('success', 'Konfirmasi pallet dilepas. Sesuaikan isi pallet pada draft perencanaan.');
    }

    public function transition(Request $request, ExportDeliveryPlan $deliveryPlan, ExportPalletPlanningService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'action' => 'required|in:reopen,cancel']);
        $service->transition($deliveryPlan->id, (int) $data['revision'], $request->user(), $data['action'] === 'cancel');
        return redirect()->route('export.pallet-plans.show', $deliveryPlan)->with('success',
            $data['action'] === 'cancel' ? 'Perencanaan dibatalkan. Reservasi lokasi dilepas.' : 'Perencanaan dibuka kembali sebagai draft.');
    }
}
