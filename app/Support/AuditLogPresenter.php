<?php

namespace App\Support;

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AuditLogPresenter
{
    private const FIELDS = [
        'box_number' => 'ID Box', 'pallet_number' => 'Nomor pallet',
        'location_code' => 'Lokasi tujuan', 'result_pallet_id' => 'ID pallet stok hasil', 'plan_revision' => 'Revisi perencanaan',
        'required_boxes' => 'Kebutuhan box', 'added_boxes' => 'Tambahan box', 'ready_cancelled' => 'Pallet siap dibuka kembali',
        'spare_mode' => 'Perlakuan stok cadangan',
        'box_limit' => 'Maksimal box pallet', 'pallet_box_limit' => 'Maksimal box pallet tujuan',
        'plan_code' => 'Kode rencana delivery', 'customer_name' => 'Customer', 'completed_at' => 'Waktu selesai',
        'duplicate_reason' => 'Alasan membuat rencana identik', 'duplicate_plan_ids' => 'ID rencana pembanding duplikasi',
        'fixed_qty' => 'Standar PCS per box', 'not_full_pcs' => 'Kebutuhan Not Full (PCS)',
        'source_box_number' => 'ID Box sumber', 'source_box_id' => 'ID stok sumber', 'new_box_number' => 'ID Box hasil',
        'split_pcs' => 'PCS yang dipecah', 'origin' => 'Asal box', 'preparation_mode' => 'Cara penyiapan',
        'delivery_order_id' => 'Delivery order', 'part_number' => 'Nomor part',
        'pcs_quantity' => 'Jumlah PCS', 'box_quantity' => 'Jumlah box',
        'total_pcs_quantity' => 'Total PCS', 'total_box_quantity' => 'Total box',
        'total_boxes' => 'Total box', 'completed_boxes' => 'Box selesai', 'box_count' => 'Jumlah box',
        'returned_box_quantity' => 'Box dikembalikan fisik', 'returned_pcs_quantity' => 'PCS dikembalikan fisik',
        'added_box_quantity' => 'Box ditambahkan ke kebutuhan', 'reduced_box_quantity' => 'Box dikurangi dari kebutuhan',
        'recommended_box_quantity' => 'Box stok direkomendasikan FIFO',
        'warehouse_location' => 'Lokasi gudang', 'location' => 'Lokasi gudang',
        'pallet' => 'Pallet', 'stored_at' => 'Tanggal masuk', 'withdrawn_at' => 'Tanggal pengambilan',
        'age_months' => 'Umur stok (bulan)', 'handled_at' => 'Tanggal Handle',
        'reactivated_until' => 'Aktif sampai',
        'qty_box' => 'PCS per box', 'name' => 'Nama', 'email' => 'Email',
        'role' => 'Role', 'is_active' => 'Akun aktif', 'password_changed' => 'Sandi diubah',
        'request_type' => 'Jenis permintaan', 'issue_type' => 'Jenis issue',
        'scanned_code' => 'Kode scan', 'session_status' => 'Status sesi',
        'verification' => 'Mode verifikasi',
        'verified_count' => 'Box diverifikasi', 'notes' => 'Catatan',
        'status' => 'Status', 'completion_status' => 'Status penyelesaian',
        'deleted' => 'Dihapus dari stok aktif', 'soft_deleted_box_count' => 'Box dihapus dari stok aktif',
        'hard_deleted_box_count' => 'Box dihapus permanen',
        'detached_shared_box_count' => 'Box dilepas dari pallet (tetap ada di pallet lain)',
        'assigned_box_count' => 'Box dialokasikan', 'assigned_existing_box_count' => 'Box stok dialokasikan',
        'created_new_box_count' => 'Box baru dibuat', 'pallets' => 'Pallet terkait',
        'auto_deleted_pallets' => 'Pallet kosong yang ikut dihapus',
    ];

    public static function actionLabel(?string $action): string
    {
        return match ($action) {
            'merged' => 'Pallet digabung',
            'created' => 'Dibuat', 'updated' => 'Diperbarui', 'completed' => 'Diselesaikan',
            'reversed' => 'Dibatalkan / dikembalikan', 'redo' => 'Ulangi delivery',
            'moved' => 'Dipindahkan', 'merged' => 'Pallet digabung', 'box_moved_batch' => 'Pindah Box Batch',
            'handled' => 'Box di-Handle',
            'ready' => 'Pallet siap', 'reduced' => 'Pengurangan box pallet', 'revised' => 'Revisi box pallet', 'reopened' => 'Dibuka untuk revisi',
            'approved' => 'Disetujui', 'rejected' => 'Ditolak',
            'input_error_closed' => 'Salah input tanpa box fisik ditutup',
            'started' => 'Dimulai', 'cancelled' => 'Dibatalkan',
            'paused' => 'Dijeda', 'resume_scheduled' => 'Jadwal lanjut diumumkan', 'resumed' => 'Dilanjutkan',
            'verified' => 'Diverifikasi', 'scanned' => 'Dipindai',
            'prepared' => 'Data disiapkan', 'split' => 'Box dipecah', 'stock_reused' => 'Stok yang sesuai digunakan',
            'finalized' => 'Perencanaan difinalkan', 'saved' => 'Draft disimpan', 'delivery_revised' => 'Rencana delivery direvisi',
            'received' => 'Box diterima', 'placed' => 'Penempatan dikonfirmasi', 'reserved' => 'Box direservasi',
            'processed' => 'Transaksi diproses', 'acknowledged' => 'Rekomendasi dimasukkan ke antrean',
            'released' => 'Reservasi customer dilepas', 'exception_created' => 'Pengecualian customer dibuat',
            'exception_cancelled' => 'Pengecualian customer dibatalkan', 'exception_consumed' => 'Pengecualian customer terpakai', 'delivery_linked' => 'Customer delivery dipetakan',
            'returned' => 'Pengembalian dikonfirmasi', 'wrong' => 'Scan tidak sesuai',
            'terminated' => 'Lock dihentikan', 'timed_out' => 'Waktu habis',
            'deleted' => 'Dihapus', 'deactivated' => 'Dinonaktifkan',
            'box_updated_by_admin_warehouse' => 'Edit Box (Admin Warehouse)',
            'box_deleted_by_stock_view' => 'Hapus Box (Stock View)',
            'pallet_deleted_by_stock_view' => 'Hapus Pallet (Stock View)',
            default => ucfirst(str_replace('_', ' ', $action ?? 'Aktivitas')),
        };
    }

    public static function typeLabel(?string $type): string
    {
        return match ($type) {
            'stock_input' => 'Input stok', 'stock_withdrawal' => 'Pengambilan stok',
            'export_fulfillment' => 'Pemenuhan permintaan ekspor',
            'export_customer' => 'Master customer Ekspor', 'export_customer_stock' => 'Reservasi customer Ekspor',
            'stock_opname' => 'Stock opname lokal', 'export_stock_opname' => 'Stock opname ekspor',
            'export_picking_issue' => 'Issue scan ekspor',
            'export_not_full' => 'Box Not Full ekspor',
            'export_delivery_plan' => 'Rencana delivery ekspor', 'export_pallet_plan' => 'Perencanaan pallet ekspor',
            'export_picking' => 'Verifikasi picking ekspor', 'export_allocation_notice' => 'Rekomendasi stok ekspor',
            'export_stock_receipt' => 'Penerimaan transfer box ekspor', 'export_pallet_merge' => 'Merge pallet ekspor', 'export_stock_reservation' => 'Reservasi stok ekspor',
            'export_pallet_location_moved' => 'Pemindahan pallet ekspor',
            'delivery_announcement' => 'Pengumuman delivery',
            'export_stock_admin' => 'Koreksi stok ekspor', 'export_stock_placement' => 'Penempatan box ekspor', 'export_receiving_batch' => 'Transaksi penerimaan ekspor',
            'delivery_pickup' => 'Pengiriman', 'delivery_assignment' => 'Assignment delivery',
            'delivery_redo' => 'Redo delivery', 'box_pallet_moved' => 'Pemindahan box',
            'expired_box' => 'Penanganan box expired',
            'export_expired_box' => 'Penanganan box expired ekspor',
            'not_full_box' => 'Box Not Full', 'delivery_pick' => 'Picking delivery',
            'delivery_issue' => 'Issue scan delivery',
            'master_location' => 'Master lokasi', 'master_part' => 'Master part',
            'user_management' => 'Kelola user', 'profile' => 'Profil pengguna',
            'role_feature_access' => 'Hak akses role',
            'pallet_location_moved' => 'Pemindahan lokasi pallet', 'pallet_merged' => 'Penggabungan pallet',
            default => 'Aktivitas stok',
        };
    }

    public static function activityLabel(AuditLog $log): ?string
    {
        return match (explode(':', $log->activity_key ?? 'record:', 2)[0]) {
            'delete-local' => 'Hapus ID Box batch Lokal',
            'delete-export' => 'Hapus ID Box batch Ekspor',
            'receive-export' => 'Penerimaan batch Ekspor',
            'place-export' => 'Penempatan batch Ekspor',
            'move-box' => $log->model === 'ExportStockBox' ? 'Pindah Box Batch Ekspor' : 'Pindah Box Batch Lokal',
            'owner-export' => 'Perubahan pemilik stok Ekspor',
            'delivery-complete' => $log->activity_member_count > 1 ? 'Selesaikan pengiriman Lokal' : null,
            'delivery-redo' => $log->activity_member_count > 1 ? 'Redo pengiriman Lokal' : null,
            'expired' => match ($log->action) {
                'bulk_start' => 'Penyerahan box expired ke QA',
                'bulk_qa' => 'Simpan hasil QA box expired',
                'bulk_packing' => 'Penyerahan box expired ke packing',
                'bulk_receive' => 'Terima box dari packing',
                default => 'Penanganan box expired',
            },
            default => null,
        };
    }

    /** @param Collection<int, AuditLog> $entries */
    public static function presentActivity(AuditLog $log, Collection $entries): array
    {
        $title = self::activityLabel($log);
        if ($title === null) {
            return self::present($log) + ['title' => self::actionLabel($log->action)];
        }

        $key = explode(':', $log->activity_key, 2)[0];
        $details = ['title' => $title, 'description' => null, 'facts' => [], 'changes' => [], 'tables' => []];
        if (in_array($key, ['delivery-complete', 'delivery-redo'], true)) {
            $snapshot = $entries->firstWhere('type', 'stock_withdrawal') ?? $log;

            return ['title' => $title] + self::present($snapshot);
        }

        $boxColumns = ['box_number' => 'ID Box', 'part_number' => 'Nomor part', 'pcs_quantity' => 'PCS'];
        $columns = $boxColumns + match ($key) {
            'delete-local', 'delete-export' => ['warehouse_location' => 'Lokasi', 'pallet' => 'Pallet'],
            'place-export' => ['from_location' => 'Lokasi asal', 'to_location' => 'Lokasi tujuan'],
            'move-box' => ['from_pallet' => 'Pallet asal', 'from_location' => 'Lokasi asal',
                'to_pallet' => 'Pallet tujuan', 'to_location' => 'Lokasi tujuan'],
            'owner-export' => ['previous_owner' => 'Pemilik sebelum aksi', 'current_owner' => 'Pemilik setelah aksi'],
            'expired' => ['status' => 'Hasil tahap', 'replacement_box_number' => 'ID Box pengganti', 'qa_notes' => 'Catatan QA'],
            default => [],
        };

        $boxes = [];
        $pallets = [];
        $reason = null;
        $reference = null;
        foreach ($entries as $entry) {
            $old = self::normalize($entry->old_values);
            $new = self::normalize($entry->new_values);
            $reference ??= $new['batch_reference'] ?? $new['activity_reference'] ?? $new['transaction_id'] ?? null;
            if (in_array($entry->model, ['Pallet', 'ExportStockPallet'], true)) {
                $pallets[] = [$old['pallet_number'] ?? ('#'.$entry->model_id), $old['location'] ?? 'Tidak tercatat'];
                continue;
            }

            $reason ??= $new['reason'] ?? ($key === 'owner-export' ? $entry->description : null);
            $box = $new + $old;
            if ($key === 'expired') {
                if ($entry->action === 'replacement_created') {
                    continue;
                }
                $box['box_number'] = $new['source_box_number'] ?? null;
            }
            if (! isset($box['box_number'])) {
                continue;
            }
            if ($key === 'owner-export') {
                $box['previous_owner'] = $old['customer_name'] ?? 'Stok Umum';
                $box['current_owner'] = $new['customer_name'] ?? 'Stok Umum';
            }
            $box['warehouse_location'] ??= $box['location'] ?? $box['location_code'] ?? null;
            $box['pallet'] ??= $box['pallet_number'] ?? (isset($box['pallets']) ? self::format('pallets', $box['pallets']) : null);
            $boxes[] = array_map(fn ($field) => isset($box[$field]) ? self::format($field, $box[$field]) : 'Tidak tercatat', array_keys($columns));
        }

        if ($reference !== null) {
            $details['facts'][] = ['label' => 'Referensi kegiatan', 'value' => $reference];
        }
        if ($reason !== null) {
            $details['facts'][] = ['label' => 'Alasan', 'value' => $reason];
        }
        if ($boxes) {
            $details['tables'][] = ['title' => 'Box terkait', 'columns' => array_values($columns), 'rows' => $boxes];
        }
        if ($pallets) {
            $details['tables'][] = ['title' => 'Pallet yang dikosongkan', 'columns' => ['Pallet', 'Lokasi'], 'rows' => $pallets];
        }

        return $details;
    }

    public static function present(AuditLog $log): array
    {
        // Read historical snapshots only; current inventory may have changed or been deleted.
        $old = self::normalize($log->old_values);
        $new = self::normalize($log->new_values);
        if ($log->model === 'DeliveryOrder' && ! isset($new['delivery_order_id'])) {
            $new['delivery_order_id'] = $log->model_id;
        }
        $changes = $facts = $tables = [];
        foreach (self::FIELDS as $key => $label) {
            if ($log->type === 'export_fulfillment' && $key === 'pallets') {
                continue;
            }
            $hasOld = array_key_exists($key, $old);
            $hasNew = array_key_exists($key, $new);
            if (! $hasOld && ! $hasNew) {
                continue;
            }
            $before = self::format($key, $old[$key] ?? null);
            $after = self::format($key, $new[$key] ?? null);
            if ($hasOld && $hasNew && $before !== $after) {
                $changes[] = compact('label', 'before', 'after');
            } else {
                // Missing keys in partial snapshots do not mean the field was cleared.
                $facts[] = ['label' => $label.(! $hasNew ? ' (sebelum aksi)' : ''), 'value' => $hasNew ? $after : $before];
            }
        }

        foreach (['old' => $old, 'new' => $new] as $side => $values) {
            foreach (['boxes', 'released_boxes', 'items', 'pallets', 'overage_adjustments', 'requirements'] as $key) {
                if ($key === 'pallets' && ! in_array($log->type, ['export_fulfillment', 'export_pallet_merge'], true)) {
                    continue;
                }
                if (! is_array($values[$key] ?? null) || ! $values[$key]) {
                    continue;
                }
                $isAdjustment = $key === 'overage_adjustments';
                $columns = $isAdjustment
                    ? ['part_number' => 'Nomor part', 'old_quantity' => 'Sebelum (PCS)', 'new_quantity' => 'Sesudah (PCS)', 'increased_by' => 'Tambahan (PCS)']
                    : ['box_number' => 'ID Box', 'part_number' => 'Nomor part', 'pcs_quantity' => 'Jumlah PCS', 'warehouse_location' => 'Lokasi gudang'];
                if ($log->type === 'export_fulfillment' && in_array($key, ['boxes', 'released_boxes'], true)) {
                    $columns += ['pallet_number' => 'Nomor pallet', 'first_received_at' => 'Pertama diterima'];
                }
                if ($log->type === 'export_fulfillment' && $key === 'items') {
                    $columns = ['part_number' => 'Nomor part', 'pcs_per_box' => 'PCS per box', 'box_quantity' => 'Jumlah box', 'pcs_quantity' => 'Total PCS'];
                }
                if ($log->type === 'export_fulfillment' && $key === 'pallets') {
                    $columns = ['pallet_number' => 'Nomor pallet', 'location' => 'Lokasi', 'total_boxes' => 'Jumlah box', 'ready_at' => 'Dikonfirmasi siap', 'ready_by' => 'ID operator'];
                }
                if ($log->type === 'export_pallet_merge' && $key === 'pallets') {
                    $columns = ['id' => 'ID pallet stok', 'pallet_number' => 'Nomor pallet', 'location_code' => 'Lokasi sumber', 'box_quantity' => 'Jumlah box'];
                }
                if ($log->type === 'export_pallet_merge' && $key === 'requirements') {
                    $columns = ['part_number' => 'Nomor part', 'pcs_per_box' => 'PCS / box', 'before' => 'Semula (box)', 'incoming' => 'Cadangan masuk', 'added' => 'Tambahan', 'after' => 'Hasil (box)'];
                }
                if ($log->type === 'export_pallet_merge' && $key === 'boxes') {
                    $columns += ['first_received_at' => 'Pertama diterima'];
                }
                $rows = [];
                foreach ($values[$key] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $row = [];
                    foreach ($columns as $field => $label) {
                        $row[] = array_key_exists($field, $item) ? self::format($field, $item[$field]) : 'Tidak tercatat';
                    }
                    $rows[] = $row;
                }
                if ($rows) {
                    $tables[] = [
                        'title' => ($key === 'requirements' ? 'Perubahan kebutuhan' : ($key === 'released_boxes' ? 'Reservasi dilepas tanpa perpindahan' : ($isAdjustment ? 'Penyesuaian jumlah delivery' : ($key === 'pallets' ? 'Rincian pallet' : ($log->type === 'export_fulfillment' && $key === 'items' ? 'Rincian kebutuhan' : 'Rincian box'))))).($side === 'old' ? ' sebelum aksi' : ' saat aksi'),
                        'columns' => array_values($columns), 'rows' => $rows,
                    ];
                }
            }
        }

        $reason = $new['reason'] ?? $old['reason'] ?? null;
        if (is_string($reason) && $reason !== $log->description) {
            $facts[] = ['label' => 'Alasan', 'value' => $reason === 'auto_deleted_after_last_box_removed' ? 'Box terakhir pada pallet telah dihapus.' : $reason];
        }
        if (isset($new['batch_reference'])) {
            $facts[] = ['label' => 'Referensi Penghapusan', 'value' => $new['batch_reference']];
        }

        return [
            'action' => self::actionLabel($log->action), 'type' => self::typeLabel($log->type),
            'description' => $log->description ?: 'Tidak ada catatan tambahan.',
            'changes' => $changes, 'facts' => $facts, 'tables' => $tables,
        ];
    }

    private static function normalize(mixed $json): array
    {
        $values = is_string($json) ? json_decode($json, true) : $json;
        if (! is_array($values)) {
            return [];
        }
        if (is_array($values['preparation'] ?? null)) {
            $preparation = $values['preparation'];
            foreach (['box_number' => 'box_number', 'source_box_number' => 'source_box_number', 'location_code' => 'warehouse_location', 'mode' => 'preparation_mode'] as $key => $field) {
                if (array_key_exists($key, $preparation) && ! array_key_exists($field, $values)) {
                    $values[$field] = $preparation[$key];
                }
            }
        }
        if (! isset($values['part_number']) && is_array($values['part_numbers'] ?? null)) {
            $values['part_number'] = implode(', ', array_filter($values['part_numbers'], 'is_scalar'));
        }
        foreach (['assigned_box', 'assigned_existing_box', 'created_new_box'] as $prefix) {
            if (is_array($values[$prefix.'_ids'] ?? null)) {
                $values[$prefix.'_count'] = count($values[$prefix.'_ids']);
            }
        }
        foreach (['from_pallet', 'to_pallet'] as $key) {
            if (array_key_exists($key, $values)) {
                $values['pallet'] = $values[$key];
            }
        }

        return $values;
    }

    private static function format(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Belum diisi';
        }
        if (in_array($key, ['origin', 'preparation_mode'], true) && is_string($value)) {
            return ['external' => 'Datang sudah dikemas', 'split' => 'Pemecahan stok penuh'][$value] ?? $value;
        }
        if ($key === 'spare_mode') {
            return ['fill' => 'Penuhi kebutuhan lebih dahulu', 'add' => 'Tambahkan sebagai kebutuhan baru'][$value] ?? (string) $value;
        }
        if (in_array($key, ['pallets', 'auto_deleted_pallets'], true) && is_array($value)) {
            $numbers = array_filter(array_map(fn ($item) => is_array($item) ? ($item['pallet_number'] ?? null) : null, $value), 'is_scalar');

            return $numbers ? implode(', ', $numbers) : (count($value) ? count($value).' pallet (nomor tidak tercatat)' : 'Tidak ada');
        }
        if (! is_scalar($value)) {
            return 'Tidak tercatat';
        }
        if ($key === 'deleted') {
            return $value ? 'Ya' : 'Tidak';
        }
        if (in_array($key, ['is_active', 'password_changed', 'verification'], true)) {
            return $value ? 'Ya' : 'Tidak';
        }
        if (in_array($key, ['stored_at', 'withdrawn_at', 'handled_at', 'reactivated_until'], true)) {
            try {
                return CarbonImmutable::parse($value)->format('d/m/Y H:i:s');
            } catch (\Throwable) {
                return 'Tanggal tidak valid';
            }
        }
        if (in_array($key, ['status', 'completion_status', 'session_status'], true)) {
            return match ((string) $value) {
                'pending' => 'Menunggu', 'completed' => 'Selesai', 'partial' => 'Sebagian selesai',
                'in_progress' => 'Sedang diproses', 'cancelled', 'canceled' => 'Dibatalkan',
                'reversed' => 'Dikembalikan', 'active' => 'Aktif', 'expired' => 'Kedaluwarsa',
                'warning' => 'Peringatan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak',
                'input_error' => 'Salah input tanpa box fisik',
                'scanning' => 'Sedang dipindai', 'blocked' => 'Diblokir',
                'at_qa' => 'Di QA', 'awaiting_packing' => 'Menunggu packing',
                'at_packing' => 'Di packing',
                default => ucfirst(str_replace('_', ' ', (string) $value)),
            };
        }
        if ($key === 'delivery_order_id') {
            return 'DO #'.$value;
        }
        if (is_numeric($value) && (str_contains($key, 'quantity') || str_ends_with($key, '_count') || in_array($key, ['total_boxes', 'completed_boxes', 'increased_by'], true))) {
            return number_format((float) $value, 0, ',', '.');
        }

        return (string) $value;
    }
}
