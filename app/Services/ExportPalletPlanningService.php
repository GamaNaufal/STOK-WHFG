<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\ExportMasterLocation;
use App\Models\ExportPalletLocationReservation;
use App\Models\ExportPalletPlan;
use App\Models\ExportPickingIssue;
use App\Models\ExportPlannedPallet;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ExportPalletPlanningService
{
    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }

    public function rows(?ExportPalletPlan $plan): array
    {
        $plan?->loadMissing('pallets.items');
        return $plan?->pallets->map(fn ($pallet) => [
            'id' => $pallet->id, 'master_location_id' => $pallet->master_location_id,
            'position' => $pallet->position, 'confirmed' => $pallet->confirmed_at !== null,
            'revision_open' => $pallet->revision_open,
            'items' => $pallet->items->map(fn ($item) => $item->only(['part_setting_id', 'pcs_per_box', 'box_quantity']))->all(),
        ])->all() ?? [];
    }

    public function requirements(ExportDeliveryPlan $delivery, array $rows): array
    {
        $allocated = [];
        $catalog = ExportBoxRequirements::catalog($delivery);
        foreach ($rows as $pallet) {
            foreach ($pallet['items'] ?? [] as $item) {
                $id = (int) $item['part_setting_id'];
                $pcs = (int) ($item['pcs_per_box'] ?? $delivery->items->firstWhere('part_setting_id', $id)?->pcs_per_box);
                $key = ExportBoxRequirements::key($id, $pcs);
                $allocated[$key] = ($allocated[$key] ?? 0) + (int) $item['box_quantity'];
            }
        }
        $result = $catalog->map(fn ($r, $key) => $r + ['allocated' => $allocated[$key] ?? 0,
            'remaining' => $r['required'] - ($allocated[$key] ?? 0)])->values()->all();
        foreach ($allocated as $key => $quantity) {
            if (!$catalog->has($key)) {
                [$id, $pcs] = array_map('intval', explode(':', $key));
                $result[] = ['key' => $key, 'part_setting_id' => $id, 'part_number' => '', 'pcs_per_box' => $pcs,
                    'required' => 0, 'allocated' => $quantity, 'remaining' => -$quantity];
            }
        }
        return $result;
    }

    public function snapshot(ExportPalletPlan $plan): array
    {
        $plan->load('pallets.items', 'reservations');
        return $plan->only(['export_delivery_plan_id', 'status', 'revision', 'delivery_revision', 'finalized_by', 'finalized_at']) + [
            'pallets' => $plan->pallets->map(fn ($pallet) => $pallet->only(['id', 'position', 'master_location_id', 'location_code', 'confirmed_at', 'confirmed_by']) + [
                'items' => $pallet->items->map(fn ($item) => $item->only(['part_setting_id', 'part_number', 'pcs_per_box', 'box_quantity']))->all(),
            ])->all(),
            'reserved_locations' => $plan->reservations->pluck('master_location_id')->all(),
        ];
    }

    public function save(int $deliveryId, array $data, User $actor): ExportPalletPlan
    {
        $action = $data['action'];
        $final = in_array($action, ['finalize', 'confirm_all'], true);
        $selected = $action === 'confirm' ? (int) ($data['selected'] ?? 0) : null;
        $permission = match ($action) {
            'revision_draft' => 'export_fulfillment_revise',
            'draft' => 'export_pallet_edit',
            default => 'export_pallet_finalize',
        };
        abort_unless($actor->canAccess($permission), 403);
        return app(ExportInventoryService::class)->transaction(function () use ($deliveryId, $data, $actor, $action, $final, $selected) {
            \App\Models\ExportDeliveryRevision::assertDeliveryAvailable($deliveryId);
            $returns = app(ExportPalletReturnService::class);
            $returns->assertClear($deliveryId);
            // All delivery/planning writes lock this parent first, including revisions and archive.
            $delivery = ExportDeliveryPlan::with('items')->lockForUpdate()->findOrFail($deliveryId);
            if ($delivery->revision !== (int) $data['delivery_revision']) {
                $this->fail('delivery_revision', 'Rencana delivery sudah berubah. Muat ulang sebelum menyimpan perencanaan.');
            }
            $plan = ExportPalletPlan::where('export_delivery_plan_id', $deliveryId)->lockForUpdate()->first();
            if (($plan?->revision ?? 0) !== (int) $data['revision']) {
                $this->fail('revision', 'Perencanaan sudah diubah pengguna lain. Muat ulang halaman.');
            }
            if ($plan?->status === 'final') {
                $this->fail('status', 'Buka revisi perencanaan sebelum mengubah hasil final.');
            }
            $before = $plan ? $this->snapshot($plan) : [];
            $existing = $plan?->pallets->keyBy('id') ?? collect();
            $confirmed = $existing->whereNotNull('confirmed_at');
            $revising = $existing->where('revision_open', true);
            if ($action === 'revision_draft' && $revising->isEmpty()) {
                $this->fail('pallets', 'Buka Revisi Pallet sebelum menyimpan perubahan.');
            }
            if ($plan) app(ExportFulfillmentService::class)->assertNoCommittedBoxes($plan, $confirmed->keys()->merge($revising->keys())->all());
            $catalog = ExportBoxRequirements::catalog($delivery);
            $historical = $plan?->pallets->flatMap->items->keyBy(fn ($i) => ExportBoxRequirements::key($i->part_setting_id, $i->pcs_per_box)) ?? collect();
            $rows = $data['pallets'];
            // Laravel can assemble validated wildcard fields out of list order when keys are omitted.
            ksort($rows, SORT_NUMERIC);
            if ($selected !== null && ! isset($rows[$selected - 1])) {
                $this->fail('pallets', 'Pilih pallet yang akan dikonfirmasi.');
            }
            $markAll = $final && ($action === 'confirm_all' || $confirmed->isNotEmpty());
            $keepPositions = $confirmed->isNotEmpty() || $revising->isNotEmpty() || $selected !== null || $markAll || ! empty($data['keep_positions']);
            $locationIds = array_values(array_filter(array_map(fn ($row) => $row['master_location_id'] ?? null, $rows)));
            if (count($locationIds) !== count(array_unique($locationIds))) {
                $this->fail('pallets', 'Satu lokasi hanya boleh dipilih untuk satu pallet dalam perencanaan.');
            }
            // A consistent lock order also serializes finalization against master edits.
            $held = $plan?->reservations->pluck('master_location_id')->all() ?? [];
            $locations = ExportMasterLocation::whereIn('id', array_unique([...$locationIds, ...$held]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $claims = ExportPalletLocationReservation::whereIn('master_location_id', $locationIds)
                ->lockForUpdate()->get()->keyBy('master_location_id');
            $seenIds = [];
            $itemCount = 0;
            foreach ($rows as $i => &$row) {
                $palletId = (int) ($row['id'] ?? 0);
                if ($palletId && (! $existing->has($palletId) || in_array($palletId, $seenIds, true))) {
                    $this->fail("pallets.$i.id", 'Identitas pallet tidak sesuai dengan perencanaan ini.');
                }
                if ($palletId) $seenIds[] = $palletId;
                $locked = $confirmed->get($palletId);
                $revision = $revising->get($palletId);
                $confirmRow = $final || $selected === $i + 1;
                if ($locked && $selected === $i + 1) {
                    $this->fail("pallets.$i.id", 'Pallet ini sudah dikonfirmasi.');
                }
                $locationId = !empty($row['master_location_id']) ? (int) $row['master_location_id'] : null;
                if ($revision && $revision->master_location_id !== $locationId && $revision->fulfillmentBoxes()
                    ->where(fn ($boxes) => $boxes->whereNotNull('placed_at')->orWhere('merge_pending_verification', true))->exists()) {
                    $this->fail("pallets.$i.master_location_id", 'Selesaikan pengembalian box sebelum mengubah lokasi pallet ini.');
                }
                if ($locationId) {
                    $location = $locations->get($locationId);
                    if (! $location) $this->fail("pallets.$i.master_location_id", 'Pilih lokasi dari master ekspor.');
                    if ((! ($locked ?? $revision) || ($locked ?? $revision)->master_location_id !== $locationId)
                        && ($location->is_occupied || $location->current_pallet_id || $location->stockLocations()->exists() || $location->stockPallet()->exists())) {
                        $this->fail("pallets.$i.master_location_id", "Lokasi {$location->code} sudah ditempati pallet fisik.");
                    }
                    $claim = $claims->get($locationId);
                    if ($claim && $claim->export_pallet_plan_id !== $plan?->id) {
                        $this->fail("pallets.$i.master_location_id", "Lokasi {$location->code} sudah direservasi perencanaan lain.");
                    }
                    if ($locked && (int) $claim?->export_planned_pallet_id !== $locked->id) {
                        $this->fail("pallets.$i.master_location_id", 'Lokasi pallet terkonfirmasi tidak lagi sesuai. Muat ulang dan periksa reservasi.');
                    }
                } elseif ($confirmRow) {
                    $this->fail("pallets.$i.master_location_id", 'Lengkapi lokasi sebelum mengonfirmasi pallet.');
                }
                if ($confirmRow && empty($row['items'])) $this->fail("pallets.$i.items", 'Pallet kosong tidak dapat dikonfirmasi.');
                $seenParts = [];
                $quantities = [];
                foreach ($row['items'] as $j => &$item) {
                    $itemCount++;
                    $partId = (int) $item['part_setting_id'];
                    $pcs = (int) ($item['pcs_per_box'] ?? $delivery->items->firstWhere('part_setting_id', $partId)?->pcs_per_box);
                    $item['pcs_per_box'] = $pcs;
                    $key = ExportBoxRequirements::key($partId, $pcs);
                    if (in_array($key, $seenParts)) $this->fail("pallets.$i.items.$j", 'Gabungkan part dan kapasitas box yang sama dalam satu baris pallet.');
                    $seenParts[] = $key;
                    if (!$catalog->has($key) && (!$historical->has($key) || $confirmRow)) {
                        $this->fail("pallets.$i.items.$j", 'Part tidak terdapat pada rencana delivery terkini. Hapus alokasi lamanya.');
                    }
                    $quantities[$key] = (int) $item['box_quantity'];
                }
                unset($item);
                if ($locked) {
                    $prior = $locked->items->mapWithKeys(fn ($item) => [
                        ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box) => $item->box_quantity,
                    ])->all();
                    if ($locked->master_location_id !== $locationId || $prior != $quantities) {
                        $this->fail("pallets.$i.items", 'Gunakan Batalkan konfirmasi atau Revisi isi pallet untuk mengubah pallet terkonfirmasi.');
                    }
                }
            }
            unset($row);
            if ($confirmed->keys()->diff($seenIds)->isNotEmpty()) {
                $this->fail('pallets', 'Pallet terkonfirmasi harus dibuka untuk revisi sebelum dihapus.');
            }
            if ($action === 'revision_draft') {
                $original = collect($this->rows($plan))->keyBy('id');
                $unchanged = $original->except($revising->keys());
                $submitted = collect($rows)->keyBy(fn ($row) => (int) ($row['id'] ?? 0));
                if ($unchanged->keys()->diff($submitted->keys())->isNotEmpty() || $submitted->keys()->diff($original->keys())->isNotEmpty()) {
                    $this->fail('pallets', 'Izin revisi hanya berlaku untuk pallet yang sedang direvisi.');
                }
                foreach ($unchanged as $id => $row) {
                    $new = $submitted->get($id);
                    if (($row['master_location_id'] ?? null) != ($new['master_location_id'] ?? null) || $row['items'] != $new['items']) {
                        $this->fail('pallets', 'Izin revisi hanya berlaku untuk pallet yang sedang direvisi.');
                    }
                }
            }
            if ($itemCount > 5000) $this->fail('pallets', 'Maksimal 5.000 baris alokasi dalam satu perencanaan.');
            if ($revising->isNotEmpty()) {
                foreach ($this->requirements($delivery, $rows) as $requirement) {
                    if ($requirement['remaining'] < 0) {
                        $this->fail('pallets', 'Alokasi '.$requirement['part_number'].' melebihi kebutuhan rencana delivery.');
                    }
                }
            }
            if ($final) {
                foreach ($this->requirements($delivery, $rows) as $requirement) {
                    if ($requirement['remaining'] !== 0) {
                        $this->fail('pallets', 'Alokasi '.$requirement['part_number'].' harus tepat '.$requirement['required'].' box, saat ini '.$requirement['allocated'].' box.');
                    }
                }
            } elseif ($selected !== null) {
                $target = $rows[$selected - 1];
                $keys = array_map(fn ($item) => ExportBoxRequirements::key((int) $item['part_setting_id'], $item['pcs_per_box']), $target['items']);
                foreach ($this->requirements($delivery, $rows) as $requirement) {
                    if ($requirement['remaining'] < 0 && in_array($requirement['key'], $keys, true)) {
                        $this->fail('pallets', 'Alokasi '.$requirement['part_number'].' melebihi kebutuhan rencana delivery.');
                    }
                }
            }
            $plan ??= new ExportPalletPlan(['export_delivery_plan_id' => $deliveryId, 'created_by' => $actor->id, 'revision' => 0]);
            $revisionChanges = [];
            foreach ($revising as $pallet) {
                $row = collect($rows)->first(fn ($candidate) => (int) ($candidate['id'] ?? 0) === $pallet->id);
                $quantities = collect($row['items'] ?? [])->mapWithKeys(fn ($item) => [
                    ExportBoxRequirements::key((int) $item['part_setting_id'], $item['pcs_per_box']) => (int) $item['box_quantity'],
                ]);
                $commitments = $pallet->fulfillmentBoxes()->with('stockBox.currentPallet')->get();
                $excess = $pallet->items->flatMap(function ($item) use ($quantities, $commitments) {
                    $matches = $commitments->where('export_planned_pallet_item_id', $item->id)
                        ->sortByDesc(fn ($box) => [$box->first_received_at->format('Y-m-d H:i:s.u'), $box->export_stock_box_id]);
                    $keep = $quantities->get(ExportBoxRequirements::key($item->part_setting_id, $item->pcs_per_box), 0);
                    return $matches->take(max(0, $matches->count() - $keep));
                });
                $revisionChanges[$pallet->position] = $returns->release($deliveryId, $pallet, $excess, $actor);
                if (($final || $selected !== null) && $revisionChanges[$pallet->position]['queued_box_numbers']) {
                    $this->fail('returns', 'Simpan draft revisi dan selesaikan antrean pengembalian sebelum mengonfirmasi pallet.');
                }
            }
            $priorRevision = $plan->revision;
            $plan->fill(['status' => $final ? 'final' : 'draft', 'revision' => $priorRevision + 1,
                'entered_fulfillment' => $plan->entered_fulfillment || $final,
                'delivery_revision' => $delivery->revision, 'updated_by' => $actor->id,
                'finalized_by' => $final ? $actor->id : null, 'finalized_at' => $final ? now() : null])->save();
            // Release claims before rebuilding them; all affected location rows remain locked.
            $plan->reservations()->whereNotIn('export_planned_pallet_id', $confirmed->keys())->delete();
            $plan->pallets()->whereNotIn('id', $seenIds)->delete();
            if (! $keepPositions) $plan->pallets()->increment('position', 1000);
            $nextPosition = (int) $existing->max('position');
            foreach ($rows as $i => $row) {
                if ($confirmed->has($row['id'] ?? null)) continue;
                $locationId = !empty($row['master_location_id']) ? (int) $row['master_location_id'] : null;
                $pallet = empty($row['id']) ? $plan->pallets()->make()
                    : ($keepPositions ? $existing->get($row['id']) : $plan->pallets()->findOrFail($row['id']));
                $position = $keepPositions ? ($pallet->position ?? ++$nextPosition) : $i + 1;
                if ($position > 65535) $this->fail('pallets', 'Nomor pallet sudah mencapai batas penyimpanan.');
                $confirmRow = $markAll || $selected === $i + 1;
                $pallet->fill(['position' => $position, 'master_location_id' => $locationId,
                    'confirmed_at' => $confirmRow ? now() : null, 'confirmed_by' => $confirmRow ? $actor->id : null,
                    'revision_open' => ! $confirmRow && $pallet->revision_open,
                    'location_code' => $locationId ? $locations->get($locationId)->code : null])->save();
                $kept = [];
                foreach ($row['items'] as $item) {
                    $key = ExportBoxRequirements::key((int) $item['part_setting_id'], $item['pcs_per_box']);
                    $part = $catalog->get($key) ?? $historical->get($key)->toArray();
                    $saved = $pallet->items()->updateOrCreate(['part_setting_id' => $item['part_setting_id'], 'pcs_per_box' => $item['pcs_per_box']], [
                        'part_number' => $part['part_number'],
                        'box_quantity' => $item['box_quantity'],
                    ]);
                    $kept[] = $saved->id;
                    if ($revising->has($pallet->id)) app(ExportFulfillmentRevisionService::class)->closeExcessReplacements($saved);
                }
                $pallet->items()->whereNotIn('id', $kept)->delete();
                // Legacy reopen retains its existing claims. New locations require confirmation.
                if ($locationId && ($final || $confirmRow || in_array($locationId, $held))) {
                    $plan->reservations()->create(['master_location_id' => $locationId,
                        'export_planned_pallet_id' => $pallet->id, 'created_at' => now()]);
                }
            }
            if ($confirmed->isNotEmpty() || $revising->isNotEmpty()) $this->carryPendingReview($plan, $priorRevision);
            $auditAction = $final ? 'finalized' : ($selected !== null ? 'pallet_confirmed' : 'saved');
            $message = match ($auditAction) {
                'finalized' => 'Perencanaan pallet difinalisasi dan lokasi direservasi.',
                'pallet_confirmed' => 'Pallet dikonfirmasi dan lokasi direservasi saat rencana masih draft.',
                default => 'Draft perencanaan pallet disimpan.',
            };
            AuditService::record('export_pallet_plan', $auditAction, 'ExportPalletPlan', $plan->id,
                $actor->id, $before, $this->snapshot($plan) + ['revision_boxes' => $revisionChanges], $message);
            if ($final || $selected !== null) {
                app(DeliveryAnnouncementService::class)->sync($delivery);
                app(ExportStockAllocationService::class)->allocate($actor);
                if ($action === 'confirm_all' && count($rows) - $confirmed->count() > 1) {
                    app(ExportPalletCalibrationService::class)->afterConfirmation($plan, $confirmed->keys()->all(), $actor);
                }
            }
            return $plan;
        });
    }

    public function assertPalletChangeAllowed(ExportPlannedPallet $pallet, string $action): void
    {
        if (ExportPickingIssue::open()->where(fn ($query) => $query->where('export_planned_pallet_id', $pallet->id)
            ->orWhereIn('box_number', $pallet->fulfillmentBoxes()->select('export_fulfillment_boxes.box_number')))->exists()) {
            $this->fail('picking', 'Selesaikan issue picking dan pengembalian box sebelum '.$action.'.');
        }
        if ($pallet->fulfillmentBoxes()->verificationActive()->exists()) {
            $this->fail('picking', 'Tidak dapat '.$action.' karena verifikasi box sedang berjalan. Selesaikan penempatan atau batalkan verifikasi.');
        }
    }

    public function unconfirm(int $deliveryId, int $palletId, int $revision, User $actor, bool $revise = false): bool
    {
        abort_unless($actor->canAccess($revise ? 'export_fulfillment_revise' : 'export_pallet_reopen'), 403);

        return app(ExportInventoryService::class)->transaction(function () use ($deliveryId, $palletId, $revision, $actor, $revise) {
            \App\Models\ExportDeliveryRevision::assertDeliveryAvailable($deliveryId);
            $returns = app(ExportPalletReturnService::class);
            if ($revise) $returns->assertClear($deliveryId);
            $delivery = ExportDeliveryPlan::lockForUpdate()->findOrFail($deliveryId);
            $plan = $delivery->palletPlan()->lockForUpdate()->firstOrFail();
            $pallet = $plan->pallets()->whereKey($palletId)->lockForUpdate()->firstOrFail();
            if ($plan->revision !== $revision || ! $pallet->isConfirmedFor($delivery, $plan)) {
                $this->fail('revision', 'Konfirmasi pallet sudah berubah. Muat ulang halaman.');
            }
            $this->assertPalletChangeAllowed($pallet, $revise ? 'merevisi pallet' : 'membatalkan konfirmasi');
            $before = $this->snapshot($plan);
            if ($plan->status === 'final') $this->retainFinalConfirmations($plan, $actor);
            $boxChanges = [];
            if ($revise) {
                \App\Models\ExportFulfillmentBox::whereKey($pallet->fulfillmentBoxes()->whereNull('placed_at')
                    ->pluck('export_fulfillment_boxes.id')->all())->update(['picking_started_at' => null]);
            } else {
                $boxChanges = $returns->release($deliveryId, $pallet, $pallet->fulfillmentBoxes()->with('stockBox.currentPallet')->get(), $actor);
                if (! $boxChanges['queued_box_numbers']) {
                    $plan->reservations()->where('export_planned_pallet_id', $pallet->id)->delete();
                }
            }
            $plan->pallets()->whereKey($pallet->id)->update(['confirmed_at' => null, 'confirmed_by' => null,
                'ready_at' => null, 'ready_by' => null, 'revision_open' => $revise,
                'fulfillment_revision' => $pallet->fulfillment_revision + 1]);
            $this->returnToDraft($plan, $actor);
            AuditService::record('export_pallet_plan', $revise ? 'pallet_revision_opened' : 'pallet_unconfirmed', 'ExportPalletPlan', $plan->id,
                $actor->id, $before, $this->snapshot($plan) + $boxChanges,
                $revise ? 'Konfirmasi dilepas untuk revisi pembagian pallet.' : 'Konfirmasi pallet dibatalkan.');
            app(DeliveryAnnouncementService::class)->sync($delivery);
            app(ExportStockAllocationService::class)->allocate($actor);

            return ! empty($boxChanges['queued_box_numbers']);
        });
    }

    public function retainFinalConfirmations(ExportPalletPlan $plan, User $actor): void
    {
        $plan->pallets()->whereNull('confirmed_at')->update([
            'confirmed_at' => $plan->finalized_at ?? now(),
            'confirmed_by' => $plan->finalized_by ?? $actor->id,
        ]);
    }

    public function returnToDraft(ExportPalletPlan $plan, User $actor): void
    {
        $priorRevision = $plan->revision;
        $plan->update(['status' => 'draft', 'revision' => $priorRevision + 1, 'updated_by' => $actor->id,
            'finalized_by' => null, 'finalized_at' => null]);
        $this->carryPendingReview($plan, $priorRevision);
    }

    private function carryPendingReview(ExportPalletPlan $plan, int $priorRevision): void
    {
        \App\Models\ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)
            ->where('plan_revision', $priorRevision)->whereNull('acknowledged_at')
            ->whereHas('boxes', fn ($boxes) => $boxes->whereNull('placed_at'))
            ->update(['plan_revision' => $plan->revision]);
    }

    public function transition(int $deliveryId, int $revision, User $actor, bool $cancel = false): void
    {
        abort_unless($actor->canAccess($cancel ? 'export_pallet_cancel' : 'export_pallet_reopen'), 403);
        app(ExportInventoryService::class)->transaction(function () use ($deliveryId, $revision, $actor, $cancel) {
            \App\Models\ExportDeliveryRevision::assertDeliveryAvailable($deliveryId);
            app(ExportPalletReturnService::class)->assertClear($deliveryId);
            $delivery = ExportDeliveryPlan::lockForUpdate()->findOrFail($deliveryId);
            $plan = ExportPalletPlan::where('export_delivery_plan_id', $deliveryId)->lockForUpdate()->firstOrFail();
            if ($plan->revision !== $revision) $this->fail('revision', 'Perencanaan sudah berubah. Muat ulang halaman.');
            if (!$cancel && $plan->status !== 'final') $this->fail('status', 'Hanya perencanaan final yang perlu dibuka untuk revisi.');
            if ($cancel && $plan->status === 'cancelled') $this->fail('status', 'Perencanaan sudah dibatalkan.');
            app(ExportFulfillmentService::class)->assertNoCommittedBoxes($plan);
            $before = $this->snapshot($plan);
            if ($cancel) {
                $ids = $plan->reservations->pluck('master_location_id');
                ExportMasterLocation::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                $plan->reservations()->delete();
            }
            $plan->pallets()->update(['confirmed_at' => null, 'confirmed_by' => null]);
            $plan->update(['status' => $cancel ? 'cancelled' : 'draft', 'revision' => $plan->revision + 1,
                'updated_by' => $actor->id, 'finalized_by' => null, 'finalized_at' => null]);
            app(DeliveryAnnouncementService::class)->sync($delivery);
            AuditService::record('export_pallet_plan', $cancel ? 'cancelled' : 'reopened', 'ExportPalletPlan', $plan->id,
                $actor->id, $before, $this->snapshot($plan), $cancel ? 'Perencanaan dibatalkan dan reservasi lokasi dilepas.' : 'Perencanaan dibuka untuk revisi, reservasi lokasi tetap ditahan.');
        });
    }

    // Called inside the delivery transaction, while its parent row is already locked.
    public function invalidateForDeliveryRevision(ExportDeliveryPlan $delivery, User $actor): void
    {
        app(ExportPalletReturnService::class)->assertClear($delivery->id);
        $plan = ExportPalletPlan::where('export_delivery_plan_id', $delivery->id)->lockForUpdate()->first();
        if (!$plan || $plan->status === 'cancelled') return;
        if ($plan->pallets()->whereNotNull('confirmed_at')->exists()) {
            $this->fail('revision', 'Selesaikan perencanaan pallet atau batalkan konfirmasi setiap pallet sebelum mengubah rencana delivery.');
        }
        app(ExportFulfillmentService::class)->assertNoCommittedBoxes($plan);
        $before = $this->snapshot($plan);
        $plan->update(['status' => 'draft', 'revision' => $plan->revision + 1, 'updated_by' => $actor->id,
            'finalized_by' => null, 'finalized_at' => null]);
        AuditService::record('export_pallet_plan', 'delivery_revised', 'ExportPalletPlan', $plan->id,
            $actor->id, $before, $this->snapshot($plan), 'Delivery direvisi, pembagian dan reservasi tetap disimpan untuk disesuaikan.');
    }
}
