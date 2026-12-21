<?php

namespace App\Services;

use App\Models\{ExportCustomer, ExportCustomerAlias, ExportCustomerStockException, ExportDeliveryPlan, ExportReceivingBatch, ExportStockBox, User};
use Illuminate\Validation\ValidationException;

class ExportCustomerService
{
    private const ARCHIVED_MESSAGE = 'Customer sudah diarsipkan. Aktifkan kembali di Master Customer sebelum digunakan.';

    public static function normalize(string $text): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($text)));
    }

    public function options()
    {
        return app(ExportCustomerStockPolicy::class)->ready()
            ? ExportCustomer::where('is_active', true)->orderBy('name')->get() : collect();
    }

    public function active(int $id): ExportCustomer
    {
        $customer = ExportCustomer::withTrashed()->find($id);
        if ($customer?->trashed()) {
            throw ValidationException::withMessages(['customer_id' => self::ARCHIVED_MESSAGE]);
        }
        if (! $customer?->is_active) throw ValidationException::withMessages(['customer_id' => 'Customer tidak ditemukan atau sudah nonaktif. Pilih customer aktif.']);
        return $customer;
    }

    public function resolve(string $name, string $code = ''): array
    {
        if (! app(ExportCustomerStockPolicy::class)->ready()) return ['status' => 'unavailable', 'customer_id' => null];
        $byName = ExportCustomerAlias::with('customer')->where('normalized', self::normalize($name))->first();
        $byCode = $code !== '' ? ExportCustomerAlias::with('customer')->where('normalized', self::normalize($code))->where('kind', 'code')->first() : null;
        if ($byName?->customer?->trashed() || $byCode?->customer?->trashed()) {
            return ['status' => 'archived', 'customer_id' => null, 'message' => self::ARCHIVED_MESSAGE];
        }
        if (($code !== '' && ! $byCode && $byName) || ($byCode && $byName && $byCode->export_customer_id !== $byName->export_customer_id)) {
            return ['status' => 'conflict', 'customer_id' => null, 'message' => 'Kode dan nama customer perlu diperiksa.'];
        }
        $match = $byCode ?? $byName;
        if (! $match) return ['status' => 'unmatched', 'customer_id' => null, 'message' => 'Nama belum terdaftar. Rencana ini dapat memakai stok Umum setelah dikonfirmasi.'];
        if (! $match->customer->is_active) return ['status' => 'inactive', 'customer_id' => null, 'message' => 'Nama ini terdaftar sebagai customer nonaktif. Pilih customer aktif atau masukkan nama di luar Master Customer.'];
        return ['status' => 'matched', 'customer_id' => $match->export_customer_id, 'customer_name' => $match->customer->name];
    }

    public function save(array $data, User $actor, ?int $id = null): ExportCustomer
    {
        abort_unless($actor->canAccess('export_customers_manage'), 403);
        app(ExportCustomerReservationService::class)->assertWrites();
        return app(ExportInventoryService::class)->withoutStockChanges(function () use ($data, $actor, $id) {
            $customer = $id ? ExportCustomer::lockForUpdate()->findOrFail($id) : new ExportCustomer;
            if ($id && $customer->revision !== (int) $data['revision']) throw ValidationException::withMessages(['revision' => 'Master customer berubah. Muat ulang sebelum menyimpan.']);
            $before = $id ? $customer->load('aliases')->toArray() : [];
            $entries = [['label' => trim($data['code']), 'kind' => 'code'], ['label' => trim($data['name']), 'kind' => 'name']];
            foreach (preg_split('/\r?\n/', $data['aliases'] ?? '') as $alias) {
                if (trim($alias) !== '') $entries[] = ['label' => trim($alias), 'kind' => 'alias'];
            }
            $normalized = [];
            foreach ($entries as $entry) {
                $key = self::normalize($entry['label']);
                if ($key === '' || mb_strlen($key) > 255) throw ValidationException::withMessages(['aliases' => 'Nama/kode/alias customer harus 1 sampai 255 karakter.']);
                $occupied = ExportCustomerAlias::where('normalized', $key)->when($id, fn ($q) => $q->where('export_customer_id', '!=', $id))->first();
                if ($occupied) {
                    $message = $occupied->customer->trashed()
                        ? self::ARCHIVED_MESSAGE
                        : 'Kode/nama/alias '.$entry['label'].' sudah dipakai customer lain.';
                    throw ValidationException::withMessages(['aliases' => $message]);
                }
                $normalized[$key] ??= $entry + ['normalized' => $key];
            }
            $customer->fill(['code' => trim($data['code']), 'name' => trim($data['name']), 'is_active' => (bool) ($data['is_active'] ?? false), 'revision' => $id ? $customer->revision + 1 : 1]);
            if (isset($data['warehouse_address'])) {
                $customer->warehouse_address = array_filter($data['warehouse_address'], fn ($value) => $value !== null);
            }
            $customer->save();
            $customer->aliases()->delete();
            $customer->aliases()->createMany(array_values($normalized));
            AuditService::record('export_customer', $id ? 'updated' : 'created', 'ExportCustomer', $customer->id, $actor->id, $before, $customer->fresh('aliases')->toArray(), 'Master customer Ekspor disimpan tanpa mengubah snapshot delivery lama.');
            return $customer;
        });
    }

    public function setArchived(int $id, int $revision, bool $archived, User $actor): void
    {
        abort_unless($actor->canAccess('export_customers_manage'), 403);
        app(ExportCustomerReservationService::class)->assertWrites();

        app(ExportInventoryService::class)->withoutStockChanges(function () use ($id, $revision, $archived, $actor) {
            $customer = ExportCustomer::withTrashed()->lockForUpdate()->findOrFail($id);
            if ($customer->revision !== $revision || $customer->trashed() === $archived) {
                throw ValidationException::withMessages(['revision' => 'Master customer berubah. Muat ulang daftar sebelum melanjutkan.']);
            }
            if ($archived) {
                $this->assertCanArchive($customer);
            }

            $before = $customer->load('aliases')->toArray();
            $customer->update(['deleted_at' => $archived ? now() : null, 'is_active' => ! $archived,
                'revision' => $customer->revision + 1]);
            AuditService::record('export_customer', $archived ? 'archived' : 'restored', 'ExportCustomer', $id,
                $actor->id, $before, $customer->toArray(), $archived ? 'Master customer Ekspor diarsipkan.' : 'Master customer Ekspor diaktifkan kembali.');
        });
    }

    private function assertCanArchive(ExportCustomer $customer): void
    {
        $belongsToCustomer = fn ($query) => $query->where('export_customer_id', $customer->id);
        $blockers = [];
        if (ExportStockBox::identityHeld()->whereHas('customerReservation', $belongsToCustomer)->exists()) {
            $blockers[] = 'masih memiliki stok box Ekspor';
        }
        if (ExportReceivingBatch::where('status', 'draft')->whereHas('items.customerSelection', $belongsToCustomer)->exists()) {
            $blockers[] = 'masih dipakai dalam draft penerimaan Ekspor';
        }
        if (ExportDeliveryPlan::whereNotIn('status', ['completed', 'cancelled'])->whereHas('customerLink', $belongsToCustomer)->exists()) {
            $blockers[] = 'masih dipakai oleh rencana delivery yang belum selesai';
        }
        if (ExportCustomerStockException::where('export_customer_id', $customer->id)->where('status', 'active')->exists()) {
            $blockers[] = 'masih memiliki pengecualian stok aktif';
        }
        if ($blockers) {
            throw ValidationException::withMessages(['customer' => 'Customer '.$customer->name.' belum dapat diarsipkan karena '.implode(', ', $blockers).'.']);
        }
    }
}
