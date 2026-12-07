<?php

namespace App\Services;

use App\Models\ExportDeliveryPlan;
use App\Models\PartSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExportDeliveryPlanService
{
    private function requestedStockSource(array $data): ?string
    {
        if (! array_key_exists('reserve_customer_stock', $data) && ! array_key_exists('reserve_general_stock', $data)) {
            return null;
        }

        return match ([(bool) ($data['reserve_customer_stock'] ?? false), (bool) ($data['reserve_general_stock'] ?? false)]) {
            [true, true] => ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL,
            [true, false] => ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER,
            [false, true] => ExportDeliveryPlan::STOCK_SOURCE_GENERAL,
            default => ExportDeliveryPlan::STOCK_SOURCE_DEFAULT,
        };
    }

    private function requestHash(array $data, User $actor, ?int $id): string
    {
        $identity = array_key_exists('customer_id', $data) ? ['customer_id' => ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
            'customer_source_name' => $data['customer_source_name'] ?? null] : [];
        if (! empty($data['general_customer_name'])) {
            $identity['general_customer_name'] = $data['general_customer_name'];
        }
        if (($stockSource = $this->requestedStockSource($data)) !== null) {
            $identity['automatic_stock_source'] = $stockSource;
        }
        return hash('sha256', json_encode([
            'actor' => $actor->id, 'target' => $id, 'revision' => $id ? (int) $data['revision'] : null,
            'plan_code' => trim((string) ($data['plan_code'] ?? '')),
            'customer_name' => trim($data['customer_name']), 'delivery_deadline' => $data['delivery_deadline'],
            'source_type' => $data['source_type'], 'source_name' => $data['source_name'] ?? null,
            'duplicate_reason' => trim($data['duplicate_reason'] ?? ''),
            'duplicate_confirmed' => in_array($data['duplicate_confirmed'] ?? null, [true, 1, '1', 'yes', 'on'], true),
            'duplicate_review_token' => $data['duplicate_review_token'] ?? '',
            'items' => array_map(fn ($row) => array_merge(['part_number' => $row['part_number'], 'pcs_quantity' => (int) $row['pcs_quantity']],
                isset($row['expected_part_setting_id']) ? ['expected_part_setting_id' => (int) $row['expected_part_setting_id']] : []), $data['items']),
        ] + $identity, JSON_THROW_ON_ERROR));
    }

    public function snapshot(ExportDeliveryPlan $plan): array
    {
        $state = [
            'plan_code' => $plan->plan_code,
            'customer_name' => $plan->customer_name,
            'delivery_deadline' => $plan->delivery_deadline->format('Y-m-d'),
            'revision' => $plan->revision, 'total_pcs' => $plan->total_pcs, 'total_boxes' => $plan->total_boxes,
            'source_type' => $plan->source_type, 'source_name' => $plan->source_name,
            'automatic_stock_source' => $plan->automaticStockSource(),
            'items' => $plan->items->map(fn ($item) => $item->only([
                'part_setting_id', 'part_number', 'document_part_number', 'pcs_quantity', 'pcs_per_box', 'box_quantity', 'not_full_pcs', 'box_composition',
            ]))->all(),
        ];
        if (app(ExportCustomerStockPolicy::class)->ready() && ($customerId = app(ExportCustomerStockPolicy::class)->customerId($plan))) {
            $state += ['customer_id' => $customerId, 'customer_source_name' => $plan->customerLink()->value('source_name')];
        }
        return $state;
    }

    public function save(array $data, User $actor, ?int $id = null): ExportDeliveryPlan
    {
        return app(ExportInventoryService::class)->transaction(function () use ($data, $actor, $id) {
            $token = $data['request_token'] ?? null;
            $hash = $token ? $this->requestHash($data, $actor, $id) : null;
            if ($token && ($previous = DB::table('export_delivery_plan_requests')->where('request_token', $token)->first())) {
                if (!hash_equals($previous->request_hash, $hash)) {
                    throw ValidationException::withMessages(['request_token' => 'Formulir ini sudah dipakai untuk penyimpanan lain. Muat ulang formulir sebelum menyimpan perubahan.']);
                }
                // Resolve successful retries before checking current revision, master capacity or archive status.
                return ExportDeliveryPlan::withTrashed()->with('items')->findOrFail($previous->export_delivery_plan_id);
            }
            $plan = $id ? ExportDeliveryPlan::with('items')->lockForUpdate()->findOrFail($id) : new ExportDeliveryPlan;
            if ($id && ($plan->status !== 'draft' || $plan->revision !== (int) $data['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Rencana sudah berubah. Muat ulang halaman sebelum menyimpan.']);
            }
            $before = $id ? $this->snapshot($plan) : [];
            $customerReady = app(ExportCustomerStockPolicy::class)->ready();
            $customerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
            $previousCustomerId = $id ? app(ExportCustomerStockPolicy::class)->customerId($plan) : null;
            $customerName = trim($data['customer_name']);
            $usesCustomerForm = $customerReady && (int) ($data['customer_reference_version'] ?? 0) === 1;
            $reviewIdentity = $usesCustomerForm
                && (! $id || $previousCustomerId || $customerId !== null || $customerName !== $plan->customer_name);
            $confirmedGeneralName = trim($data['general_customer_name'] ?? '');
            if ($reviewIdentity) {
                $unchangedLink = $previousCustomerId && $customerName === $plan->customer_name
                    && ($customerId === null || $customerId === $previousCustomerId);
                $nameMatch = $unchangedLink
                    ? ['status' => 'matched', 'customer_id' => $previousCustomerId]
                    : app(ExportCustomerService::class)->resolve($customerName);
                if ($nameMatch['status'] === 'matched') {
                    if ($customerId && $customerId !== (int) $nameMatch['customer_id']) {
                        throw ValidationException::withMessages(['customer_id' => 'Nama atau alias customer tidak sesuai dengan pilihan master. Pilih ulang customer sebelum menyimpan.']);
                    }
                    if ($confirmedGeneralName !== '') {
                        throw ValidationException::withMessages(['customer_id' => 'Nama customer sudah terdaftar. Periksa kembali Master Customer sebelum menyimpan.']);
                    }
                    $customerId = (int) $nameMatch['customer_id'];
                } elseif ($nameMatch['status'] === 'unmatched' && $customerId === null) {
                    if ($confirmedGeneralName !== $customerName) {
                        throw ValidationException::withMessages(['general_customer_name' => 'Konfirmasikan bahwa delivery ini akan memakai stok Umum.']);
                    }
                } else {
                    throw ValidationException::withMessages(['customer_id' => $nameMatch['message'] ?? 'Periksa kembali nama customer dan pilihan Master Customer.']);
                }
                $data['customer_id'] = $customerId;
            } elseif ($customerReady && (! $id || $customerName !== $plan->customer_name)) {
                $nameMatch = app(ExportCustomerService::class)->resolve($customerName);
                if ($nameMatch['status'] === 'archived') {
                    throw ValidationException::withMessages(['customer_id' => $nameMatch['message']]);
                }
            }
            if (! array_key_exists('customer_id', $data) && $previousCustomerId) {
                $customerId = $previousCustomerId;
                if (trim($data['customer_name']) !== $plan->customer_name) throw ValidationException::withMessages(['customer_id' => 'Pilih identitas master untuk mengganti customer rencana yang sudah dipetakan.']);
            }
            $stockSource = $this->requestedStockSource($data) ?? $plan->automaticStockSource();
            if ($customerId === null && in_array($stockSource, [ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER, ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL], true)) {
                throw ValidationException::withMessages(['reserve_customer_stock' => 'Box Customer hanya tersedia untuk delivery yang terhubung ke Master Customer.']);
            }
            $masterCustomer = null;
            if ($customerId) {
                if (! $customerReady) throw ValidationException::withMessages(['customer_id' => 'Master customer belum tersedia.']);
                $masterCustomer = $customerId === $previousCustomerId ? \App\Models\ExportCustomer::findOrFail($customerId) : app(ExportCustomerService::class)->active($customerId);
            }
            if ($id && $previousCustomerId !== $customerId && \App\Models\ExportFulfillmentBox::whereHas('plannedItem.pallet.palletPlan', fn ($q) => $q->where('export_delivery_plan_id', $plan->id))->exists()) {
                throw ValidationException::withMessages(['customer_id' => 'Customer delivery berkomitmen tidak boleh diganti sebelum komitmen dilepas.']);
            }
            $existing = $id ? $plan->items->keyBy('part_setting_id') : collect();
            $numbers = array_column($data['items'], 'part_number');
            $parts = PartSetting::with('documentNumbers')->where(fn ($q) => $q->whereIn('part_number', $numbers)
                ->orWhereHas('documentNumbers', fn ($aliases) => $aliases->whereIn('document_number', $numbers))
                ->orWhereIn('id', $existing->keys()))->orderBy('id')->lockForUpdate()->get();
            $mapping = app(PartDocumentNumberService::class);
            $savedDocuments = $existing->keyBy(fn ($item) => $item->document_part_number ?? $item->part_number);
            $items = [];
            $errors = [];
            $seen = [];
            foreach ($data['items'] as $index => $row) {
                // A saved document code remains bound to its historical product on edit.
                $savedItem = $savedDocuments->get($row['part_number']);
                try {
                    $part = $savedItem ? $parts->firstWhere('id', $savedItem->part_setting_id)
                        : $mapping->resolve($row['part_number'], $parts);
                } catch (ValidationException $error) {
                    $errors["items.{$index}.part_number"] = implode(' ', \Illuminate\Support\Arr::flatten($error->errors()));
                    continue;
                }
                if (! $part) {
                    $errors["items.{$index}.part_number"] = 'Nomor part belum terdaftar pada master bersama.';
                    continue;
                }
                if (isset($row['expected_part_setting_id']) && (int) $row['expected_part_setting_id'] !== (int) $part->id) {
                    $errors["items.{$index}.part_number"] = 'Pemetaan kode dokumen berubah setelah pratinjau. Muat ulang dan periksa kembali produk tujuan.';
                    continue;
                }
                if (isset($seen[$part->id])) {
                    $errors["items.{$index}.part_number"] = 'Beberapa kode mengacu ke part yang sama. Gabungkan jumlah PCS dalam satu baris.';
                    continue;
                }
                $seen[$part->id] = true;
                // Existing rows keep their capacity snapshot when the master changes.
                $capacity = (int) ($existing->get($part->id)?->pcs_per_box ?? $part->qty_box);
                $quantity = (int) $row['pcs_quantity'];
                if ($capacity < 1) {
                    $errors["items.{$index}.pcs_quantity"] = 'Kapasitas box pada master bersama belum valid.';
                    continue;
                }
                $items[] = ['part_setting_id' => $part->id, 'part_number' => $part->part_number,
                    'document_part_number' => $row['part_number'] === $part->part_number
                        ? ($existing->get($part->id)?->document_part_number ?? $row['part_number']) : $row['part_number'],
                    'position' => $index + 1, 'pcs_quantity' => $quantity,
                    'pcs_per_box' => $capacity, 'box_quantity' => (int) ceil($quantity / $capacity), 'not_full_pcs' => $quantity % $capacity];
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $code = \App\Support\DeliveryPlanCode::normalize(array_key_exists('plan_code', $data) ? $data['plan_code'] : $plan->plan_code);
            if ($code === '') throw ValidationException::withMessages(['plan_code' => 'Kode rencana delivery wajib diisi.']);
            if (DB::table('export_delivery_plan_codes')->where('code',$code)->when($id,fn($q)=>$q->where('export_delivery_plan_id','!=',$id))->exists()) {
                throw ValidationException::withMessages(['plan_code' => 'Kode rencana delivery sudah pernah digunakan. Gunakan kode lain, kode tetap unik setelah selesai, dibatalkan atau diarsipkan.']);
            }
            $plan->fill([
                'plan_code' => $code,
                'customer_name' => $masterCustomer ? ($id && $previousCustomerId === $customerId ? $plan->customer_name : $masterCustomer->name) : trim($data['customer_name']), 'delivery_deadline' => $data['delivery_deadline'],
                'status' => 'draft', 'revision' => $id ? $plan->revision + 1 : 1,
                'source_type' => $data['source_type'], 'source_name' => $data['source_name'] ?? null,
                'automatic_stock_source' => $stockSource,
                'total_pcs' => array_sum(array_column($items, 'pcs_quantity')),
                'total_boxes' => array_sum(array_column($items, 'box_quantity')),
                'created_by' => $id ? $plan->created_by : $actor->id, 'updated_by' => $actor->id,
            ])->save();
            if ($customerReady && array_key_exists('customer_id', $data)) {
                if ($customerId) $plan->customerLink()->updateOrCreate([], ['export_customer_id' => $customerId,
                    'source_name' => trim($data['customer_source_name'] ?? '') !== '' ? $data['customer_source_name'] : trim($data['customer_name'])]);
                elseif ($previousCustomerId && $usesCustomerForm) $plan->customerLink()->delete();
                elseif ($previousCustomerId) throw ValidationException::withMessages(['customer_id' => 'Konfirmasikan perubahan customer melalui formulir rencana delivery.']);
            }
            $plan->items()->whereNotIn('part_setting_id', array_column($items, 'part_setting_id'))->delete();
            foreach ($items as $item) {
                $plan->items()->updateOrCreate(['part_setting_id' => $item['part_setting_id']], $item);
            }
            $plan->load('items');
            if ($id) app(ExportPalletPlanningService::class)->invalidateForDeliveryRevision($plan, $actor);
            app(ExportNotFullService::class)->sync($plan, $actor);
            app(DeliveryAnnouncementService::class)->sync($plan);
            AuditService::record('export_delivery_plan', $id ? 'updated' : 'created', 'ExportDeliveryPlan',
                $plan->id, $actor->id, $before, $this->snapshot($plan),
                'Rencana delivery ekspor disimpan.');
            if ($token) {
                DB::table('export_delivery_plan_requests')->insert(['request_token' => $token, 'request_hash' => $hash,
                    'export_delivery_plan_id' => $plan->id, 'created_by' => $actor->id,
                    'action' => $id ? 'update' : 'create', 'created_at' => now()]);
            }

            return $plan;
        });
    }
}
