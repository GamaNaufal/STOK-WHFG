<?php

namespace App\Services;

use App\Models\{ExportDeliveryRevision, ExportMasterLocation, ExportNotFullRequest, ExportPalletPlan, ExportPickingIssue, ExportStockAllocationNotice, ExportStockPallet, User};
use Illuminate\Validation\ValidationException;

final class ExportPalletCalibrationService
{
    public function __construct(private ExportPalletOptimizer $optimizer) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['calibration' => $message]);
    }

    /** Only the planning transaction invokes this, after FIFO has selected the IDs. */
    public function afterConfirmation(ExportPalletPlan $plan, array $previouslyConfirmed, User $actor): void
    {
        $state = $this->state($plan, $previouslyConfirmed);
        $rows = $this->optimizer->optimize($state['rows'], $state['boxes'], $state['itemLimit']);
        if ($rows !== $state['rows']) {
            $this->persist($plan, $state, $rows, $actor, true);
        }
    }

    public function editor(int $deliveryId, User $actor): array
    {
        abort_unless($actor->canAccess('export_pallet_calibrate'), 403);
        return app(ExportInventoryService::class)->withoutStockChanges(function () use ($deliveryId) {
            $plan = $this->plan($deliveryId);
            $state = $this->state($plan);
            $locations = $this->locations($plan, array_column($state['rows'], 'id'))->orderBy('code')->get(['id', 'code']);
            return ['delivery' => $plan->deliveryPlan, 'state' => $state + ['locations' => $locations]];
        });
    }

    public function submit(int $deliveryId, array $data, User $actor, bool $preview): array
    {
        abort_unless($actor->canAccess('export_pallet_calibrate'), 403);
        $inventory = app(ExportInventoryService::class);
        $operation = function () use ($deliveryId, $data, $actor, $preview) {
            ExportDeliveryRevision::assertDeliveryAvailable($deliveryId);
            app(ExportPalletReturnService::class)->assertClear($deliveryId);
            $plan = $this->plan($deliveryId);
            $state = $this->state($plan);
            if (! hash_equals($state['token'], $data['token'])) {
                $this->fail('Reservasi, lokasi atau progres persiapan sudah berubah. Muat ulang kalibrasi.');
            }
            $rows = $this->validateRows($data['rows'], $state, $plan);
            if ($preview) return $this->optimizer->optimize($rows, $state['boxes'], $state['itemLimit']);
            $this->persist($plan, $state, $rows, $actor, false);
            return [];
        };
        return $preview ? $inventory->withoutStockChanges($operation) : $inventory->transaction($operation);
    }

    private function plan(int $deliveryId): ExportPalletPlan
    {
        return ExportPalletPlan::currentForPlacement()->where('export_delivery_plan_id', $deliveryId)
            ->where(fn ($q) => $q->where('status', 'final')->orWhereHas('pallets', fn ($p) => $p->whereNotNull('confirmed_at')))
            ->firstOrFail();
    }

    /** A missing slot has a part and PCS count but never a fictitious stock ID. */
    private function state(ExportPalletPlan $plan, array $excluded = []): array
    {
        $plan->load(['deliveryPlan', 'reservations', 'pallets.items' => fn ($q) => $q->withCount('pendingReplacements'),
            'pallets.items.fulfillmentBoxes' => fn ($q) => $q->orderBy('id'),
            'pallets.items.fulfillmentBoxes.allocationNotice',
            'pallets.items.fulfillmentBoxes.stockBox.currentPallet' => fn ($q) => $q->withCount('boxes')]);
        $ids = $plan->pallets->modelKeys();
        $claims = $plan->reservations->keyBy('export_planned_pallet_id');
        $physical = ExportStockPallet::whereIn('export_planned_pallet_id', $ids)->pluck('export_planned_pallet_id')->flip();
        $notFull = ExportNotFullRequest::pending()->whereIn('export_planned_pallet_id', $ids)->pluck('export_planned_pallet_id')->flip();
        $issues = ExportPickingIssue::open()->get(['export_planned_pallet_id', 'box_number']);
        $issuePallets = $issues->pluck('export_planned_pallet_id')->filter()->flip();
        $issueBoxes = $issues->pluck('box_number')->filter()->flip();
        $rows = $boxes = $locked = $parts = $versions = [];
        $itemLimit = 5000;
        foreach ($plan->pallets as $pallet) {
            $id = $pallet->id;
            $versions[$id] = $pallet->fulfillment_revision;
            $reason = match (true) {
                in_array($id, $excluded, true) => 'Dikonfirmasi sebelumnya',
                ! $pallet->isConfirmedFor($plan->deliveryPlan, $plan) => 'Belum dikonfirmasi',
                $pallet->ready_at !== null => 'Siap kirim',
                $physical->has($id) => 'Sudah ditempatkan',
                $claims->get($id)?->master_location_id !== $pallet->master_location_id => 'Periksa reservasi lokasi',
                $notFull->has($id) => 'Menunggu Box Not Full',
                $issuePallets->has($id) => 'Issue picking',
                default => null,
            };
            $missing = $selected = [];
            foreach ($pallet->items as $item) {
                $key = ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box);
                $parts[$key] = $item->only(['part_setting_id', 'part_number', 'pcs_per_box']);
                $gap = $item->box_quantity - $item->fulfillmentBoxes->count();
                if ($gap > 0) $missing[$key] = $gap;
                if ($item->pending_replacements_count || $gap < 0) $reason ??= 'Periksa penggantian box';
                foreach ($item->fulfillmentBoxes as $f) {
                    $stock = $f->stockBox;
                    $source = $stock?->currentPallet;
                    $reason ??= match (true) {
                        $f->placed_at !== null => 'Sudah ditempatkan',
                        $f->picking_started_at || $f->verification_token || $f->picking_verified_at => 'Persiapan berlangsung',
                        $issueBoxes->has($f->box_number) => 'Issue picking',
                        ! $f->allocationNotice?->automatic_preparation || $f->merge_pending_verification => 'Tugas khusus atau tinjauan FIFO',
                        ! $source || $source->retired_at || ! $source->master_location_id || $source->export_planned_pallet_id || $stock->state !== 'stored'
                            || $stock->expiry_label === 'Expired' || $stock->expired_status === 'handled'
                            || $f->part_setting_id != $item->part_setting_id || $f->pcs_quantity != $item->pcs_per_box
                            || $stock->box_number !== $f->box_number || $stock->part_setting_id != $item->part_setting_id
                            || $stock->pcs_quantity != $item->pcs_per_box || $stock->identity_cycle != $f->identity_cycle => 'Periksa stok sumber',
                        default => null,
                    };
                    if ($reason) continue;
                    $selected[$f->id] = ['number' => $f->box_number, 'part' => $key, 'source' => $source->id,
                        'pallet' => $source->number, 'location' => $source->location_code, 'physical' => $source->boxes_count,
                        'fifo' => [$stock->first_received_at->getTimestamp(), $stock->id], 'revision' => $stock->revision];
                }
            }
            if ($reason) {
                $itemLimit -= $pallet->items->count();
                $locked[] = ['position' => $pallet->position, 'location' => $pallet->location_code, 'reason' => $reason];
                continue;
            }
            $boxes += $selected;
            $rows[] = ['id' => $id, 'position' => $pallet->position, 'location' => $pallet->master_location_id,
                'boxes' => array_keys($selected), 'missing' => $missing];
        }
        $token = hash('sha256', json_encode([$plan->id, $plan->revision, $versions, $rows, $boxes, $locked], JSON_THROW_ON_ERROR));
        return compact('rows', 'boxes', 'parts', 'locked', 'token', 'itemLimit');
    }

    private function locations(ExportPalletPlan $plan, array $editable)
    {
        $blocked = $plan->pallets->whereNotIn('id', $editable)->pluck('master_location_id')->filter();
        return ExportMasterLocation::where('is_occupied', false)->whereNull('current_pallet_id')
            ->whereDoesntHave('stockLocations')->whereDoesntHave('stockPallet')->whereNotIn('id', $blocked)
            ->where(fn ($q) => $q->whereDoesntHave('reservation')->orWhereHas('reservation',
                fn ($r) => $r->where('export_pallet_plan_id', $plan->id)->whereIn('export_planned_pallet_id', $editable)));
    }

    private function validateRows(array $rows, array $state, ExportPalletPlan $plan): array
    {
        if (! $state['boxes'] || count($rows) + count($state['locked']) > 500) {
            $this->fail('Diperlukan reservasi yang dapat dipindah dan maksimal 500 pallet.');
        }
        $editable = array_column($state['rows'], 'position', 'id');
        $next = $plan->pallets->max('position');
        $remaining = $used = $seen = $locations = [];
        foreach ($state['rows'] as $old) {
            foreach ($old['missing'] as $key => $n) $remaining[$key] = ($remaining[$key] ?? 0) + $n;
        }
        $items = 0;
        foreach ($rows as &$row) {
            $id = $row['id'];
            if ($id !== null && (! isset($editable[$id]) || isset($used[$id]))) {
                $this->fail('Pallet terkunci, berulang, atau berasal dari RD lain.');
            }
            if ($id !== null) $used[$id] = true;
            $row['position'] = $id ? $editable[$id] : ++$next;
            if ($row['position'] > 65535) $this->fail('Nomor pallet melebihi batas.');
            $locations[] = $row['location'];
            $keys = [];
            foreach ($row['boxes'] as $box) {
                if (! is_int($box) || ! isset($state['boxes'][$box]) || isset($seen[$box])) {
                    $this->fail('Setiap ID Box harus berasal dari reservasi yang tersedia dan hanya dipakai sekali.');
                }
                $seen[$box] = true;
                $keys[$state['boxes'][$box]['part']] = true;
            }
            foreach ($row['missing'] as $key => $qty) {
                if (! is_int($qty) || $qty < 1 || $qty > ($remaining[$key] ?? 0)) {
                    $this->fail('Kekurangan per part dan PCS harus mengikuti rencana awal.');
                }
                $remaining[$key] -= $qty;
                $keys[$key] = true;
            }
            $items += count($keys);
            if (! $keys || count($keys) > 500 || $items > $state['itemLimit']) {
                $this->fail('Pallet wajib terisi, maksimal 500 baris per pallet dan 5.000 baris per rencana.');
            }
        }
        unset($row);
        if (count($seen) !== count($state['boxes']) || array_sum($remaining)) {
            $this->fail('Alokasikan seluruh ID Box dan sisa kebutuhan sebelum menyimpan.');
        }
        $valid = $this->locations($plan, array_keys($editable))->whereIn('id', $locations)->orderBy('id')->lockForUpdate()->get();
        if ($valid->count() !== count($locations)) $this->fail('Lokasi dipakai lebih dari sekali atau sudah tidak tersedia.');
        return $rows;
    }

    private function persist(ExportPalletPlan $plan, array $state, array $rows, User $actor, bool $automatic): void
    {
        $old = array_column($state['rows'], null, 'id');
        $pallets = $plan->pallets->keyBy('id');
        $commitments = $plan->pallets->flatMap->items->flatMap->fulfillmentBoxes->keyBy('id');
        $locations = ExportMasterLocation::whereIn('id', array_column($rows, 'location'))->orderBy('id')->lockForUpdate()->pluck('code', 'id');
        $before = app(ExportPalletPlanningService::class)->snapshot($plan);
        if (! $automatic) {
            $previous = $plan->revision;
            $plan->update(['revision' => $previous + 1, 'updated_by' => $actor->id]);
            ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)->where('plan_revision', $previous)
                ->whereNull('acknowledged_at')->update(['plan_revision' => $plan->revision]);
        }
        if (! $automatic) $plan->reservations()->whereIn('export_planned_pallet_id', array_keys($old))->delete();
        $keep = $targets = [];
        $notice = null;
        foreach ($rows as &$row) {
            $pallet = $row['id'] ? $pallets[$row['id']] : $plan->pallets()->make([
                'position' => $row['position'], 'confirmed_at' => now(), 'confirmed_by' => $actor->id,
            ]);
            $pallet->fill(['location_code' => $locations[$row['location']], 'master_location_id' => $row['location'],
                'fulfillment_revision' => $pallet->fulfillment_revision + 1])->save();
            $row['id'] = $pallet->id;
            if (! $automatic) {
                $plan->reservations()->create(['export_planned_pallet_id' => $pallet->id,
                    'master_location_id' => $row['location'], 'created_at' => now()]);
            }
            $quantities = $row['missing'];
            foreach ($row['boxes'] as $id) {
                $key = $state['boxes'][$id]['part'];
                $quantities[$key] = ($quantities[$key] ?? 0) + 1;
            }
            $items = [];
            foreach ($quantities as $key => $qty) {
                $part = $state['parts'][$key];
                $item = $pallet->items()->updateOrCreate(['part_setting_id' => $part['part_setting_id'], 'pcs_per_box' => $part['pcs_per_box']],
                    ['part_number' => $part['part_number'], 'box_quantity' => $qty]);
                $items[$key] = $item;
                $keep[$pallet->id][] = $item->id;
                $item->setRelation('pallet', $pallet);
            }
            $pallet->setRelation('palletPlan', $plan);
            foreach ($row['boxes'] as $id) {
                $notice ??= app(ExportStockAllocationNoticeService::class)->preparation($plan, $actor);
                $f = $commitments[$id];
                $item = $items[$state['boxes'][$id]['part']];
                $targets[$pallet->id] = $pallet;
                if ($f->export_planned_pallet_item_id == $item->id && $f->allocation_notice_id == $notice->id) continue;
                $f->stockBox->assertEligible();
                app(ExportCustomerStockPolicy::class)->assertForItem($f->stockBox, $item, $f->id, $f->automatic_general_stock);
                $f->update(['export_planned_pallet_item_id' => $item->id, 'allocation_notice_id' => $notice->id]);
            }
        }
        unset($row);
        // Delete obsolete items only after every foreign key has moved.
        foreach ($old as $id => $unused) {
            if (! isset($keep[$id])) $pallets[$id]->delete();
            else $pallets[$id]->items()->whereNotIn('id', $keep[$id])->delete();
        }
        foreach ($targets as $target) app(ExportPickingService::class)->applyPreparationScanRules($target, $notice->id);
        $assignments = fn ($list) => collect($list)->mapWithKeys(fn ($row) => [$row['position'] => array_map(
            fn ($id) => $state['boxes'][$id]['number'], $row['boxes'])])->all();
        AuditService::record('export_pallet_plan', 'calibrated', 'ExportPalletPlan', $plan->id, $actor->id,
            $before + ['box_assignments' => $assignments($old)],
            app(ExportPalletPlanningService::class)->snapshot($plan) + ['box_assignments' => $assignments($rows),
                'selection_mode' => $automatic ? 'automatic' : 'manual'],
            $automatic ? 'Kalibrasi otomatis setelah Konfirmasi Semua.' : 'Pembagian reservasi pallet dikalibrasi oleh operator.');
        app(DeliveryAnnouncementService::class)->sync($plan->deliveryPlan);
    }
}
