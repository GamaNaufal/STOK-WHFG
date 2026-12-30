<?php

namespace App\Support;

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AuditLogPresenter
{
    private const FIELDS = [
        'reference' => 'Referensi', 'identity_cycle' => 'Penggunaan ID ke',
        'first_received_at' => 'Tanggal FIFO / pertama diterima', 'processed_at' => 'Waktu diproses',
        'started_at' => 'Waktu mulai', 'approved_at' => 'Waktu keputusan', 'confirmed_at' => 'Dikonfirmasi',
        'source_pallets' => 'Pallet asal', 'from_location' => 'Lokasi asal', 'to_location' => 'Lokasi tujuan',
        'return_location_code' => 'Lokasi pengembalian', 'no_physical_box' => 'Tanpa box fisik',
        'box_numbers' => 'ID Box terkait', 'total_pcs' => 'Jumlah seluruh PCS', 'standard_pcs_quantity' => 'PCS standar',
        'withdrawal_batch_id' => 'Referensi pengeluaran', 'restored_not_full_boxes' => 'Box Not Full kembali',
        'cancelled_requests' => 'Pengajuan dibatalkan', 'state' => 'Kondisi stok',
        'original_stored_at' => 'Tanggal FIFO asal', 'replacement_box_number' => 'ID Box pengganti',
        'sent_qa_at' => 'Diserahkan ke QA', 'qa_decided_at' => 'Keputusan QA', 'qa_notes' => 'Catatan QA',
        'sent_packing_at' => 'Diserahkan ke packing', 'usable_until' => 'Batas aktif',
        'received_at' => 'Diterima kembali', 'label_issued_at' => 'Label diterbitkan',
        'revision' => 'Revisi', 'delivery_revision' => 'Revisi delivery', 'delivery_deadline' => 'Tenggat delivery',
        'source_name' => 'Sumber', 'owner_customer_name' => 'Pemilik stok', 'recipient_customer_name' => 'Customer tujuan',
        'automatic_stock_source' => 'Sumber alokasi', 'automatic_general_stock' => 'Otomatis dari stok umum',
        'selection_mode' => 'Cara pemilihan', 'already_at_target' => 'Sudah di pallet tujuan',
        'order_status' => 'Status DO setelah aksi', 'released_locations' => 'Lokasi yang dibebaskan',
        'target_box_count' => 'Jumlah box di pallet tujuan',
        'required_boxes' => 'Kebutuhan box di pallet', 'required_pcs_per_box' => 'Kebutuhan PCS per box',
        'allocation_position' => 'Urutan alokasi part pada proses ini',
        'recommendation_transaction' => 'Transaksi rekomendasi', 'finalized_at' => 'Difinalkan',
        'message' => 'Pesan pengumuman', 'enabled' => 'Aktif', 'quota_type' => 'Jenis batas', 'quota' => 'Batas',
        'document_numbers' => 'Nomor dokumen', 'dashboard_mode' => 'Dashboard yang dibuka',
        'locks_at' => 'Waktu penguncian', 'baseline' => 'Box acuan awal', 'present' => 'Box saat pemeriksaan', 'tracked' => 'Box dipantau',
        'found' => 'Box ditemukan', 'missing' => 'Box belum ditemukan', 'arrivals' => 'Box masuk sejak awal',
        'departed' => 'Box keluar sejak awal', 'scans' => 'Seluruh scan', 'ng' => 'Scan NG', 'duplicates' => 'Scan duplikat',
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
            'announced' => 'Penguncian diumumkan', 'owner_changed' => 'Pemilik diubah',
            'archived' => 'Diarsipkan', 'restored' => 'Diaktifkan kembali', 'damage_replaced' => 'Box rusak diganti',
            'revision_pending' => 'Menunggu revisi', 'revision_cancelled' => 'Revisi dibatalkan',
            'pallet_confirmed' => 'Pallet dikonfirmasi', 'pallet_unconfirmed' => 'Konfirmasi pallet dibatalkan',
            'calibrated' => 'Kalibrasi pallet',
            'pallet_revision_opened' => 'Revisi pallet dibuka', 'boxes_returned' => 'Box dikembalikan',
            'verification_started' => 'Verifikasi dimulai', 'verification_cancelled' => 'Verifikasi dibatalkan',
            'sent_qa', 'bulk_start' => 'Diserahkan ke QA', 'bulk_qa' => 'Hasil QA dicatat',
            'qa_passed' => 'Lolos QA', 'qa_rejected' => 'Ditolak QA',
            'sent_packing', 'bulk_packing' => 'Diserahkan ke packing',
            'packing_received', 'bulk_receive' => 'Diterima dari packing', 'replacement_created' => 'ID pengganti diterbitkan',
            'not_full_restored' => 'Box Not Full dikembalikan',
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
            'other' => 'Koreksi stok',
            default => ucfirst(str_replace('_', ' ', $type ?: 'Aktivitas terdahulu')),
        };
    }

    public static function headline(AuditLog $log): string
    {
        return self::activityLabel($log) ?? match ($log->type.'.'.$log->action) {
            'stock_withdrawal.completed' => 'Stok keluar',
            'stock_withdrawal.reversed' => 'Stok dikembalikan',
            'export_fulfillment.completed' => 'Stok keluar untuk delivery Ekspor',
            'stock_input.created' => 'Stok diterima',
            'other.box_updated_by_admin_warehouse' => 'Koreksi box',
            'other.box_deleted_by_stock_view' => 'Hapus box',
            'other.pallet_deleted_by_stock_view' => 'Hapus pallet',
            'delivery_pick.scanned' => 'Scan final berhasil',
            'delivery_pick.started' => 'Picking Lokal dimulai',
            'delivery_pick.verified' => 'Verifikasi awal box berhasil',
            'delivery_pick.cancelled' => 'Picking Lokal dibatalkan',
            'delivery_pick.timed_out' => 'Waktu verifikasi habis',
            'delivery_pick.terminated' => 'Sesi picking dihentikan',
            'stock_opname.completed' => 'Stock Opname Lokal selesai',
            'export_stock_opname.completed' => 'Stock Opname Ekspor selesai',
            'pallet_merged.merged', 'export_pallet_merge.merged' => 'Pallet digabung',
            'pallet_location_moved.moved', 'export_pallet_location_moved.moved' => 'Pallet berpindah lokasi',
            'not_full_box.approved', 'export_not_full.approved' => 'Box Not Full disetujui',
            'not_full_box.rejected', 'export_not_full.rejected' => 'Box Not Full ditolak',
            'delivery_issue.created' => 'Kendala scan memblokir picking',
            'delivery_issue.approved' => 'Kendala disetujui, sesi dibuka kembali',
            'delivery_assignment.created' => 'Box dialokasikan ke delivery',
            'delivery_redo.redo' => 'Redo pengiriman Lokal',
            default => self::typeLabel($log->type).' · '.self::actionLabel($log->action),
        };
    }

    /** List queries only project summary fields from the representative record. */
    public static function preview(AuditLog $log): string
    {
        $do = $log->snapshot_delivery_order_id ?: ($log->model === 'DeliveryOrder' ? $log->model_id : null);
        $boxes = $log->activity_box_count ?: $log->snapshot_box_count;
        $pcs = $log->snapshot_total_pcs_quantity ?? $log->snapshot_total_pcs ?? $log->snapshot_pcs_quantity;
        $batch = $log->activity_box_count > 1 && ! in_array($log->type, ['stock_withdrawal', 'delivery_redo'], true);
        $parts = [
            $do ? 'DO #'.$do : null, $log->snapshot_plan_code, $log->snapshot_reference,
            $log->snapshot_customer_name,
            is_numeric($log->snapshot_found) && is_numeric($log->snapshot_present)
                ? "{$log->snapshot_found} dari {$log->snapshot_present} box ditemukan" : null,
            is_numeric($log->snapshot_missing) ? $log->snapshot_missing.' belum ditemukan' : null,
            ! $batch && $log->snapshot_box_number ? 'Box '.$log->snapshot_box_number : null,
            ! $batch ? $log->snapshot_part_number : null,
            is_numeric($boxes) ? number_format($boxes, 0, ',', '.').' box'.($log->activity_box_count ? ' terkait' : '') : null,
            ! $batch && is_numeric($pcs) ? number_format($pcs, 0, ',', '.').' PCS' : null,
            ! $batch ? $log->snapshot_pallet_number : null,
            ! $batch ? ($log->snapshot_warehouse_location ?? $log->snapshot_location) : null,
            ! $batch && $log->snapshot_to_location ? ($log->snapshot_from_location ?: 'Belum ditempatkan').' → '.$log->snapshot_to_location : null,
        ];

        return implode(' · ', array_filter($parts, fn ($part) => filled($part)));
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

            $details = ['title' => $title] + self::present($snapshot);
            $orderStatus = $entries->firstWhere('action', 'redo')?->getNewValuesArray()['order_status'] ?? null;
            if ($snapshot->type === 'stock_withdrawal' && is_scalar($orderStatus)) {
                $details['facts'][] = ['label' => self::FIELDS['order_status'], 'value' => self::format('order_status', $orderStatus)];
            }
            $restored = $entries->firstWhere('action', 'not_full_restored');
            if ($restored && $restored->id !== $snapshot->id) {
                foreach (['restored_not_full_boxes', 'cancelled_requests'] as $field) {
                    $value = $restored->getNewValuesArray()[$field] ?? null;
                    if (is_numeric($value)) {
                        $details['facts'][] = ['label' => self::FIELDS[$field], 'value' => $value];
                    }
                }
            }

            return $details;
        }

        $boxColumns = ['box_number' => 'ID Box', 'part_number' => 'Nomor part', 'pcs_quantity' => 'PCS'];
        $columns = $boxColumns + match ($key) {
            'delete-local', 'delete-export' => ['warehouse_location' => 'Lokasi', 'pallet' => 'Pallet', 'stored_at' => 'Tanggal FIFO'],
            'receive-export' => ['first_received_at' => 'Tanggal FIFO', 'state' => 'Status penerimaan'],
            'place-export' => ['from_location' => 'Lokasi asal', 'to_location' => 'Lokasi tujuan', 'first_received_at' => 'Tanggal FIFO',
                'from_pallet' => 'Pallet asal', 'to_pallet' => 'Pallet tujuan'],
            'move-box' => ['from_pallet' => 'Pallet asal', 'from_location' => 'Lokasi asal',
                'to_pallet' => 'Pallet tujuan', 'to_location' => 'Lokasi tujuan'],
            'owner-export' => ['previous_owner' => 'Pemilik sebelum aksi', 'current_owner' => 'Pemilik setelah aksi', 'first_received_at' => 'Tanggal FIFO'],
            'expired' => ['status' => 'Hasil tahap', 'replacement_box_number' => 'ID Box pengganti', 'qa_notes' => 'Catatan QA',
                'original_stored_at' => 'Tanggal FIFO asal', 'usable_until' => 'Aktif sampai'],
            default => [],
        };

        $boxes = [];
        $pallets = [];
        $reason = null;
        $reference = null;
        $pcs = [];
        $results = [];
        $released = [];
        foreach ($entries as $entry) {
            $old = self::normalize($entry->old_values);
            $new = self::normalize($entry->new_values);
            $reference ??= $new['batch_reference'] ?? $new['activity_reference'] ?? $new['transaction_id'] ?? null;
            if ($key === 'move-box') {
                if (! $details['changes'] && isset($old['target_box_count'], $new['target_box_count'])) {
                    $details['changes'][] = ['label' => self::FIELDS['target_box_count'],
                        'before' => self::format('target_box_count', $old['target_box_count']),
                        'after' => self::format('target_box_count', $new['target_box_count'])];
                }
                if (! empty($new['source_released']) && is_scalar($old['from_location'] ?? null)) {
                    $released[] = $old['from_location'];
                }
            }
            if ($entry->type === 'export_receiving_batch') {
                foreach (['first_received_at', 'processed_at'] as $field) {
                    if (isset($new[$field])) {
                        $details['facts'][] = ['label' => self::FIELDS[$field], 'value' => self::format($field, $new[$field])];
                    }
                }
            }
            if (in_array($entry->model, ['Pallet', 'ExportStockPallet'], true)) {
                $pallets[] = [self::format('pallet_number', $old['pallet_number'] ?? ('#'.$entry->model_id)),
                    self::format('location', $old['location'] ?? 'Tidak tercatat')];
                continue;
            }

            $reason ??= $new['reason'] ?? ($key === 'owner-export' ? $entry->description : null);
            $box = $new + $old;
            $box['stored_at'] ??= $box['first_received_at'] ?? null;
            if ($key === 'expired') {
                if ($entry->action === 'replacement_created') {
                    continue;
                }
                $box['box_number'] = $new['source_box_number'] ?? null;
                $box['original_stored_at'] ??= $box['original_first_received_at'] ?? null;
            }
            if (! isset($box['box_number'])) {
                continue;
            }
            if (is_numeric($box['pcs_quantity'] ?? null)) {
                $pcs[] = (int) $box['pcs_quantity'];
            }
            if ($key === 'expired' && isset($box['status'])) {
                $results[] = self::format('status', $box['status']);
            }
            if ($key === 'owner-export') {
                $box['previous_owner'] = $old['customer_name'] ?? 'Stok Umum';
                $box['current_owner'] = $new['customer_name'] ?? 'Stok Umum';
            }
            $box['warehouse_location'] ??= $box['location'] ?? $box['location_code'] ?? null;
            $box['pallet'] ??= $box['pallet_number'] ?? (isset($box['pallets']) ? self::format('pallets', $box['pallets']) : null);
            $boxes[] = array_map(fn ($field) => isset($box[$field]) ? self::format($field, $box[$field]) : 'Tidak tercatat', array_keys($columns));
        }

        if (is_scalar($reference)) {
            $details['facts'][] = ['label' => 'Referensi kegiatan', 'value' => $reference];
        }
        if ($released) {
            $details['facts'][] = ['label' => self::FIELDS['released_locations'], 'value' => implode(', ', array_unique($released))];
        }
        if (is_scalar($reason)) {
            $details['facts'][] = ['label' => 'Alasan', 'value' => $reason];
        }
        if ($boxes) {
            $details['insight'] = count($boxes).' box terkait'.(count($pcs) === count($boxes) ? ' · '.number_format(array_sum($pcs), 0, ',', '.').' PCS' : '');
            foreach (array_count_values($results) as $status => $count) {
                $details['insight'] .= " · {$count} {$status}";
            }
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
        if ($log->model === 'DeliveryOrder' && $log->model_id && ! isset($new['delivery_order_id'])) {
            $new['delivery_order_id'] = $log->model_id;
        }
        $changes = $facts = $tables = [];
        foreach (self::FIELDS as $key => $label) {
            if ($key === 'box_count' && isset($new['total_box_quantity']) && ($new['box_count'] ?? null) === $new['total_box_quantity'] && ! isset($old['box_count'])) {
                continue;
            }
            if ($key === 'stored_at' && in_array($log->model, ['Box', 'DeliveryPickItem'], true)) {
                $label = 'Tanggal FIFO';
            }
            if (in_array($log->type, ['export_fulfillment', 'export_pallet_plan', 'export_pallet_merge'], true) && $key === 'pallets') {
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

        if ($log->type === 'role_feature_access') {
            self::permissions($old, $new, $facts);
        }
        if ($log->model === 'DeliveryPickSession' && $log->model_id) {
            $facts[] = ['label' => 'Sesi picking', 'value' => '#'.$log->model_id];
        } elseif ($log->type && is_numeric($new['pick_session_id'] ?? null)) {
            $facts[] = ['label' => 'Sesi picking', 'value' => '#'.$new['pick_session_id']];
        }
        foreach (['old' => $old, 'new' => $new] as $side => $values) {
            foreach (['boxes', 'released_boxes', 'items', 'pallets', 'overage_adjustments', 'requirements', 'transactions'] as $key) {
                if ($key === 'pallets' && ! in_array($log->type, ['export_fulfillment', 'export_pallet_plan', 'export_pallet_merge'], true)) {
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
                    $columns += ['pallet_number' => 'Nomor pallet', 'first_received_at' => 'Tanggal FIFO / pertama diterima'];
                    if (array_column($values[$key], 'owner_customer')) {
                        $columns['owner_customer'] = 'Pemilik stok';
                    }
                    if (array_column($values[$key], 'reserved_at')) {
                        $columns += ['reserved_at' => 'Dialokasikan', 'automatic_general_stock' => 'Otomatis dari stok umum',
                            'picking_required' => 'Wajib picking', 'picking_verified_at' => 'Verifikasi picking', 'placed_at' => 'Ditempatkan'];
                    }
                }
                if ($key === 'boxes' && $log->type === 'stock_withdrawal') {
                    $columns['warehouse_location'] = $log->action === 'reversed' ? 'Lokasi kembali' : 'Lokasi asal';
                    $columns += ['pallet_number' => 'Pallet', 'stored_at' => 'Tanggal FIFO', 'identity_cycle' => 'Penggunaan ID ke'];
                    if ($log->action === 'completed') {
                        $columns += ['scanned_at' => 'Scan final', 'scanner' => 'Petugas scan'];
                    }
                }
                if ($key === 'boxes' && in_array($log->type, ['stock_input', 'delivery_assignment', 'pallet_merged', 'export_picking'], true)) {
                    unset($columns['warehouse_location']);
                    $columns['stored_at'] = 'Tanggal FIFO';
                    if ($log->type === 'pallet_merged') {
                        $columns['from_pallet'] = 'Pallet asal';
                        $columns['from_location'] = 'Lokasi asal';
                    }
                }
                if ($key === 'transactions') {
                    $columns = ['code' => 'Transaksi', 'location' => 'Lokasi pallet', 'box_count' => 'Jumlah box'];
                }
                if ($key === 'items' && in_array($log->type, ['export_fulfillment', 'export_delivery_plan'], true)) {
                    $columns = ['part_number' => 'Nomor part', 'pcs_per_box' => 'PCS per box', 'box_quantity' => 'Jumlah box', 'pcs_quantity' => 'Total PCS'];
                }
                if ($log->type === 'export_fulfillment' && $key === 'pallets') {
                    $columns = ['pallet_number' => 'Nomor pallet', 'location' => 'Lokasi', 'total_boxes' => 'Jumlah box', 'ready_at' => 'Dikonfirmasi siap', 'ready_by' => 'ID operator'];
                }
                if ($log->type === 'export_pallet_merge' && $key === 'pallets') {
                    $columns = ['id' => 'ID pallet stok', 'pallet_number' => 'Nomor pallet', 'location_code' => 'Lokasi sumber', 'box_quantity' => 'Jumlah box'];
                }
                if ($log->type === 'export_pallet_plan' && $key === 'pallets') {
                    $columns = ['position' => 'Pallet', 'location_code' => 'Lokasi', 'confirmed_at' => 'Konfirmasi',
                        'part_number' => 'Part', 'pcs_per_box' => 'PCS per box', 'box_quantity' => 'Jumlah box'];
                    $rows = [];
                    foreach ($values[$key] as $pallet) {
                        if (! is_array($pallet)) {
                            continue;
                        }
                        $items = is_array($pallet['items'] ?? null) ? $pallet['items'] : [];
                        foreach ($items ?: [[]] as $item) {
                            $rows[] = $pallet + (is_array($item) ? $item : []);
                        }
                    }
                    $values[$key] = $rows;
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
                    $heading = match ($key) {
                        'requirements' => 'Perubahan kebutuhan', 'released_boxes' => 'Reservasi dilepas tanpa perpindahan',
                        'overage_adjustments' => 'Penyesuaian jumlah delivery', 'pallets' => 'Rincian pallet',
                        'transactions' => 'Rekomendasi per pallet', 'items' => 'Rincian kebutuhan',
                        default => 'Rincian box',
                    };
                    $tables[] = [
                        'title' => $heading.($side === 'old' ? ' sebelum aksi' : ' saat aksi'),
                        'columns' => array_values($columns), 'rows' => $rows,
                    ];
                }
            }
        }

        $reason = $new['reason'] ?? $old['reason'] ?? null;
        if (is_string($reason) && $reason !== $log->description) {
            $facts[] = ['label' => 'Alasan', 'value' => $reason === 'auto_deleted_after_last_box_removed' ? 'Box terakhir pada pallet telah dihapus.' : $reason];
        }
        if (is_scalar($new['batch_reference'] ?? null)) {
            $facts[] = ['label' => 'Referensi Penghapusan', 'value' => $new['batch_reference']];
        }

        return [
            'action' => self::actionLabel($log->action), 'type' => self::typeLabel($log->type),
            'description' => $log->description ?: 'Tidak ada catatan tambahan.',
            'changes' => $changes, 'facts' => $facts, 'tables' => $tables, 'insight' => self::insight($log, $old, $new),
        ];
    }

    private static function permissions(array $old, array $new, array &$facts): void
    {
        if (! is_array($new['permissions'] ?? null)) {
            return;
        }
        $after = array_filter($new['permissions'], 'is_string');
        $before = is_array($old['permissions'] ?? null) ? array_filter($old['permissions'], 'is_string') : null;
        $sets = $before === null ? ['Izin saat aksi' => $after] : [
            'Izin ditambahkan' => array_diff($after, $before), 'Izin dicabut' => array_diff($before, $after),
        ];
        foreach ($sets as $label => $keys) {
            $labels = array_map(fn ($key) => config('feature_access.features')[$key]['label'] ?? str_replace('_', ' ', $key), $keys);
            $facts[] = ['label' => $label, 'value' => $labels ? implode(', ', $labels) : 'Tidak ada'];
        }
    }

    private static function insight(AuditLog $log, array $old, array $new): ?string
    {
        if (in_array($log->type, ['stock_opname', 'export_stock_opname'], true)) {
            if ($log->action === 'completed' && isset($new['found'], $new['present'], $new['missing'])) {
                return sprintf('%d dari %d box ditemukan, %d belum ditemukan. Scan NG dan duplikat dihitung terpisah.',
                    $new['found'], $new['present'], $new['missing']);
            }
            return match ($log->action) {
                'paused' => 'Mutasi stok dibuka selama jeda. Scan opname ditahan.',
                'resumed' => 'Stok dibandingkan kembali. Box baru dan box yang berubah perlu dipindai ulang.',
                'started' => 'Mutasi stok terkunci untuk lingkup yang diperiksa.',
                default => null,
            };
        }
        if ($log->type === 'stock_withdrawal' && is_numeric($new['total_pcs_quantity'] ?? null)) {
            $verb = $log->action === 'reversed' ? 'kembali ke gudang' : 'keluar dari gudang';
            $count = $new['total_box_quantity'] ?? (is_array($new['boxes'] ?? null) ? count($new['boxes']) : null);
            return number_format($new['total_pcs_quantity'], 0, ',', '.').' PCS '.$verb.(is_numeric($count) ? ' · '.$count.' box' : '');
        }
        if (in_array($log->type, ['not_full_box', 'export_not_full'], true) && isset($new['fixed_qty'], $new['pcs_quantity'])) {
            $effect = match ($new['request_type'] ?? null) {
                'additional' => 'Tambahan order menambah kebutuhan saat disetujui.',
                'supplement' => 'Pelengkap memakai sisa kebutuhan yang sudah ada.',
                default => '',
            };
            return sprintf('Isi %d dari standar %d PCS. %s', $new['pcs_quantity'], $new['fixed_qty'], $effect);
        }
        if (in_array($log->type, ['other', 'export_stock_admin'], true)) {
            foreach (['stored_at', 'first_received_at'] as $field) {
                if (isset($old[$field], $new[$field]) && $old[$field] !== $new[$field]) {
                    return 'Tanggal FIFO dikoreksi. Prioritas pengambilan dan umur stok dapat berubah.';
                }
            }
            if (isset($old['pcs_quantity'], $new['pcs_quantity']) && $old['pcs_quantity'] !== $new['pcs_quantity']) {
                return sprintf('Perubahan isi box %+d PCS', (int) $new['pcs_quantity'] - (int) $old['pcs_quantity']);
            }
        }
        return match ($log->type.'.'.$log->action) {
            'export_stock_reservation.reserved' => match ($new['selection_mode'] ?? null) {
                'manual' => 'Box pengganti dipilih manual. Periksa part, isi dan pemilik stok terhadap kebutuhan RD.',
                'automatic' => 'Sistem mencocokkan part dan PCS per box dengan kebutuhan pallet. Dalam kelompok stok yang diizinkan, prioritas mengikuti waktu penerimaan pertama lalu ID internal.',
                default => null,
            },
            'delivery_pick.verified' => 'Verifikasi awal berhasil. Box masih perlu dipindai pada scan final.',
            'delivery_pick.scanned' => 'Scan final tercatat. Stok keluar setelah seluruh pengiriman dikonfirmasi.',
            'delivery_assignment.created' => 'Box dialokasikan untuk pesanan. Pengeluaran dicatat terpisah setelah picking selesai.',
            'export_fulfillment.ready' => 'Pallet siap dan isinya terkunci. Pengiriman masih menunggu penyelesaian RD.',
            'export_picking.wrong' => 'Scan tidak sesuai. Periksa keputusan dan pengembalian pada kendala scan.',
            'delivery_issue.created' => 'Scan final dihentikan sampai kendala disetujui.',
            default => null,
        };
    }

    public static function normalize(mixed $json): array
    {
        $values = is_string($json) ? json_decode($json, true) : $json;
        if (! is_array($values)) {
            return [];
        }
        if (is_array($values['preparation'] ?? null)) {
            $preparation = $values['preparation'];
            foreach (['box_number' => 'box_number', 'source_box_number' => 'source_box_number', 'location_code' => 'warehouse_location',
                'mode' => 'preparation_mode', 'pallet_number' => 'pallet_number', 'customer_name' => 'customer_name', 'plan_code' => 'plan_code'] as $key => $field) {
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
        if (in_array($key, ['source_pallets', 'released_locations', 'box_numbers', 'document_numbers', 'duplicate_plan_ids'], true) && is_array($value)) {
            return implode(', ', array_filter($value, 'is_scalar')) ?: 'Tidak ada';
        }
        if (in_array($key, ['origin', 'preparation_mode'], true) && is_string($value)) {
            return ['external' => 'Datang sudah dikemas', 'split' => 'Pemecahan stok penuh'][$value] ?? $value;
        }
        if ($key === 'spare_mode' && is_scalar($value)) {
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
        if (in_array($key, ['is_active', 'password_changed', 'verification', 'already_at_target', 'automatic_general_stock', 'picking_required', 'enabled', 'no_physical_box'], true)) {
            return $value ? 'Ya' : 'Tidak';
        }
        if ($key === 'dashboard_mode') {
            return \App\Models\RoleFeatureAccess::DASHBOARD_MODES[$value] ?? (string) $value;
        }
        if ($key === 'role') {
            return config('feature_access.roles')[$value] ?? (string) $value;
        }
        if (in_array($key, ['selection_mode', 'request_type', 'automatic_stock_source', 'issue_type'], true)) {
            return [
                'supplement' => 'Pelengkap', 'additional' => 'Tambahan order', 'customer' => 'Stok customer',
                'customer_then_general' => 'Stok customer dahulu, lalu stok umum', 'general' => 'Stok umum',
                'default' => 'Aturan bawaan', 'manual' => 'Manual', 'automatic' => 'Otomatis', 'reservation' => 'Reservasi',
                'scan_mismatch' => 'Di luar daftar picking', 'box_expired' => 'Box kedaluwarsa',
                'wrong_box' => 'Box di luar rekomendasi', 'missing_location' => 'Lokasi asal tidak ditemukan',
                'box_withdrawn' => 'Box sudah keluar', 'unknown_box' => 'Box tidak dikenal',
            ][$value] ?? ucfirst(str_replace('_', ' ', (string) $value));
        }
        if (str_ends_with($key, '_at') || str_ends_with($key, '_until')) {
            try {
                return CarbonImmutable::parse($value)->setTimezone(config('app.timezone'))->format('d/m/Y H:i:s');
            } catch (\Throwable) {
                return 'Tanggal tidak valid';
            }
        }
        if (in_array($key, ['status', 'state', 'completion_status', 'session_status', 'order_status'], true)) {
            return match ((string) $value) {
                'processing' => 'Sedang diproses',
                'paused' => 'Dijeda', 'received' => 'Diterima, menunggu penempatan', 'stored' => 'Tersimpan',
                'removed' => 'Dihapus', 'returned' => 'Dikembalikan', 'awaiting_return' => 'Menunggu pengembalian',
                'verified' => 'Terverifikasi', 'scanned' => 'Sudah dipindai', 'redone' => 'Pengiriman dibuka kembali',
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
