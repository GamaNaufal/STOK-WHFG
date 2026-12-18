<?php

namespace App\Http\Controllers;

use App\Models\ExportDamagedBoxReplacement;
use App\Models\ExportStockBox;
use App\Models\ExportStockPallet;
use App\Models\PartSetting;
use App\Models\User;
use App\Services\ExportCustomerStockPolicy;
use App\Services\ExportDamagedBoxService;
use App\Services\ExportStockAdminService;
use App\Services\ExportStockHistoryService;
use App\Services\StockBoxBatchSelection;
use App\Services\StockBoxDeletionBatch;
use Illuminate\Http\Request;

class ExportStockAdminController extends Controller
{
    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor?->canAccess('export_stock_manage'), 403);

        return $actor;
    }

    private function confirmation(Request $request, array $rules): array
    {
        return $request->validate($rules + [
            'confirmed' => 'accepted',
            'reason' => 'required|string|min:3|max:500',
        ], [
            'confirmed.accepted' => 'Konfirmasikan aksi sebelum melanjutkan.',
            'reason.required' => 'Isi alasan untuk dicatat dalam riwayat.',
        ]);
    }

    public function box(Request $request, ExportStockBox $stockBox, ExportStockAdminService $service)
    {
        $actor = $this->actor($request);
        $stockBox->load('currentPallet');
        $editLocked = $stockBox->reactivated_until !== null || $service->boxBlockReason($stockBox) !== null;
        $parts = $actor->canAccess('export_stock_edit') && ! $editLocked
            ? PartSetting::orderBy('part_number')->get(['part_number', 'qty_box'])
            : collect();

        return response()->view('export.stock.manage-box', ['box' => $stockBox, 'editLocked' => $editLocked, 'parts' => $parts])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateBox(Request $request, ExportStockBox $stockBox, ExportStockAdminService $service)
    {
        $actor = $this->actor($request);
        $data = $this->confirmation($request, [
            'revision' => 'required|integer|min:1',
            'part_number' => 'required|string|max:100',
            'pcs_quantity' => 'required|integer|min:1|max:4294967295',
            'first_received_at' => 'required|date_format:Y-m-d\TH:i',
            'box_number' => 'prohibited',
        ]);
        $service->updateBox($stockBox->id, $data, $actor);

        return redirect()->route('export.stock.box-manage', $stockBox)->with('success', 'Data box ekspor diperbarui.');
    }

    public function deleteBox(Request $request, ExportStockBox $stockBox, ExportStockAdminService $service)
    {
        $actor = $this->actor($request);
        $data = $this->confirmation($request, ['revision' => 'required|integer|min:1', 'physically_removed' => 'sometimes|accepted']);
        $replacement = $service->deleteBox($stockBox->id, $data, $actor);
        if ($replacement) {
            return redirect()->route('export.stock.damaged-replacement', $replacement)
                ->with('success', 'Box dihapus dari stok dan alokasinya dilepas. Pilih pengganti untuk pallet yang terkait.');
        }

        return redirect()->route('export.stock.box-history', ['box_number' => $stockBox->box_number])
            ->with('success', 'Box dihapus dari stok aktif. Riwayat tetap tersedia.');
    }

    public function damagedReplacement(Request $request, ExportDamagedBoxReplacement $replacement, ExportDamagedBoxService $service)
    {
        $actor = $this->actor($request);
        abort_unless($actor->canAccess('export_stock_delete_box'), 403);
        $data = $request->validate(['q' => 'nullable|string|max:100']);
        $replacement->load(['damagedBox', 'replacementBox', 'item.pallet.palletPlan.deliveryPlan']);
        $item = $replacement->item;
        $delivery = $item?->pallet->palletPlan->deliveryPlan;
        $needed = $service->needsReplacement($replacement);
        $search = $data['q'] ?? '';
        $fifo = $needed ? $service->fifo($item, $delivery) : null;
        $candidates = $needed ? $service->candidates($item)
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($search) {
                $match->where('box_number', 'like', '%'.$search.'%')
                    ->orWhereHas('customerReservation.customer', fn ($customer) => $customer->where('name', 'like', '%'.$search.'%'));
            }))->paginate(25)->withQueryString() : null;
        $ownerId = app(ExportCustomerStockPolicy::class)->customerId($delivery);
        $canUseOtherOwner = $actor->canAccess('export_stock_customer_exception') && config('export_customer_stock.writes_enabled');

        return response()->view('export.stock.damaged-replacement',
            compact('replacement', 'item', 'delivery', 'needed', 'search', 'fifo', 'candidates', 'ownerId', 'canUseOtherOwner'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function assignDamagedReplacement(Request $request, ExportDamagedBoxReplacement $replacement, ExportDamagedBoxService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'mode' => 'required|in:fifo,manual', 'candidate' => 'required|string|regex:/^[1-9][0-9]*:[1-9][0-9]*$/D',
            'pallet_revision' => 'required|integer|min:0', 'plan_revision' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:500',
        ]);
        $service->assign($replacement->id, $data, $actor);

        return redirect()->route('export.stock.damaged-replacement', $replacement)
            ->with('success', 'Box pengganti direservasi. Lanjutkan penempatan ke pallet tujuan.');
    }

    public function previewBoxDeletion(Request $request, ExportStockAdminService $service, StockBoxDeletionBatch $batch)
    {
        abort_unless($this->actor($request)->canAccess('export_stock_delete_box'), 403);

        return response()->json($batch->review($request, ExportStockBox::INVENTORY_SCOPE,
            $service->inspectBoxDeletion(StockBoxBatchSelection::numbers($request))));
    }

    public function deleteBoxBatch(Request $request, ExportStockAdminService $service, StockBoxDeletionBatch $batch)
    {
        $actor = $this->actor($request);
        abort_unless($actor->canAccess('export_stock_delete_box'), 403);
        $review = $batch->confirmation($request, ExportStockBox::INVENTORY_SCOPE);
        $service->deleteBoxBatch($review, $actor, $batch);

        return response()->json(['count' => count($review['numbers']), 'reference' => $review['reference']]);
    }

    public function pallet(Request $request, ExportStockPallet $pallet, ExportStockAdminService $service)
    {
        $this->actor($request);
        abort_if($pallet->retired_at || $pallet->export_planned_pallet_id, 404);

        return response()->view('export.stock.manage-pallet', ['pallet' => $pallet] + $service->inspectPallet($pallet))
            ->header('Cache-Control', 'private, no-store');
    }

    public function updatePalletLimit(Request $request, ExportStockPallet $pallet, ExportStockAdminService $service)
    {
        $actor = $this->actor($request);
        $data = $this->confirmation($request, ['fingerprint' => 'required|string|size:64',
            'box_limit' => 'required|integer|min:0|max:4294967295']);
        $service->updatePalletLimit($pallet->id, $data, $actor);

        return redirect()->route('export.stock.pallet-manage', $pallet)->with('success', 'Batas maksimal box diperbarui.');
    }

    public function deletePallet(Request $request, ExportStockPallet $pallet, ExportStockAdminService $service)
    {
        $actor = $this->actor($request);
        $count = $service->deletePallet($pallet->id, $this->confirmation($request, ['fingerprint' => 'required|string|size:64']), $actor);

        return redirect()->route('export.stock.index', ['mode' => 'pallet'])
            ->with('success', 'Pallet dan '.$count.' box dihapus dari stok aktif.');
    }

    public function history(Request $request, ExportStockHistoryService $service)
    {
        $this->actor($request);
        $data = $request->validate(['box_number' => ['nullable', 'string', 'regex:/^[0-9]{8}$/'], 'box_id' => ['nullable', 'integer', 'min:1']]);
        $number = $data['box_number'] ?? '';
        $uses = $number !== '' ? ExportStockBox::withTrashed()->with(['currentPallet', 'receiver'])
            ->where('box_number', $number)->orderByDesc('identity_cycle')->get() : collect();
        $box = isset($data['box_id']) ? $uses->firstWhere('id', (int) $data['box_id']) : $uses->first();
        $events = $box ? $service->events($box) : collect();
        $damageReplacement = $box && $request->user()->canAccess('export_stock_delete_box')
            ? ExportDamagedBoxReplacement::where('damaged_box_id', $box->id)->first() : null;

        return response()->view('export.stock.box-history', compact('number', 'box', 'events', 'uses', 'damageReplacement'))
            ->header('Cache-Control', 'private, no-store');
    }
}
