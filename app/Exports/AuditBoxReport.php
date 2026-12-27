<?php

namespace App\Exports;

use App\Models\AuditLog;
use App\Support\AuditCatalog;
use App\Support\AuditLogPresenter;
use Illuminate\Support\Collection;

final class AuditBoxReport
{
    public readonly AuditSheet $sheet;

    public function __construct()
    {
        $this->sheet = new AuditSheet('03 Rincian Box', [
            'Waktu aktivitas' => 23, 'Referensi' => 20, 'Aktivitas' => 31, 'Lingkup' => 13, 'Petugas' => 23,
            'Qty (PCS)' => 13, 'Qty (Box)' => 12, 'Part Number' => 21, 'Keterangan' => 44,
            'ID Box' => 17, 'Tanggal FIFO' => 23, 'Umur saat aksi (hari)' => 15, 'Siklus ID' => 12,
            'Pallet asal' => 17, 'Lokasi asal' => 16, 'Pallet tujuan' => 18, 'Lokasi tujuan' => 17,
            'Pallet tercatat' => 18, 'Lokasi tercatat' => 16, 'Scan final' => 23, 'Petugas scan' => 23,
            'Customer' => 26, 'Pemilik stok' => 24, 'Dialokasikan' => 23, 'Verifikasi picking' => 23,
            'Ditempatkan' => 23, 'ID pengganti' => 17, 'Kaitan pencarian' => 19, 'ID aktivitas' => 32, 'Nomor audit' => 15,
        ], ['Waktu aktivitas', 'Tanggal FIFO', 'Scan final', 'Dialokasikan', 'Verifikasi picking', 'Ditempatkan'], [
            'Umur saat aksi (hari)', 'Siklus ID', 'Pallet asal', 'Lokasi asal', 'Pallet tujuan', 'Lokasi tujuan',
            'Pallet tercatat', 'Lokasi tercatat', 'Scan final', 'Petugas scan', 'Customer', 'Pemilik stok',
            'Dialokasikan', 'Verifikasi picking', 'Ditempatkan', 'ID pengganti', 'Kaitan pencarian',
        ], ['Kaitan pencarian' => ['ID Box cocok' => 'positive']]);
    }

    /** Counts refer to this activity, never to supplementary FIFO candidates or a second confirmation log. */
    public function append(Collection $entries, AuditLog $subject, array $data, string $reference, string $term, AuditWorkbookSummary $summary): array
    {
        $count = $sum = 0;
        $complete = true;
        foreach ($entries as $entry) {
            if ($entry !== $subject && $subject->type === 'stock_withdrawal') {
                continue;
            }
            if ($entry->action === 'replacement_created' && str_starts_with($entry->activity_key, 'expired:')) {
                continue;
            }
            $values = $entry === $subject ? $data
                : AuditLogPresenter::normalize($entry->new_values) + AuditLogPresenter::normalize($entry->old_values);
            $boxes = array_filter((array) ($values['boxes'] ?? []), 'is_array');
            $single = ! $boxes && (isset($values['box_number']) || isset($values['source_box_number']));
            if ($single) {
                $boxes = [$values];
            }
            foreach ($boxes as $box) {
                $count++;
                $pcs = is_numeric($box['pcs_quantity'] ?? null) ? (int) $box['pcs_quantity'] : null;
                $complete = $complete && $pcs !== null;
                $sum += $pcs ?? 0;
                $number = $box['box_number'] ?? $box['source_box_number'] ?? null;
                $part = $box['part_number'] ?? $values['part_number'] ?? null;
                $summary->part($part);
                $date = AuditSheet::date($box['first_received_at'] ?? $box['original_first_received_at']
                    ?? $box['original_stored_at'] ?? ($entry->type === 'stock_input' && $single ? null : ($box['stored_at'] ?? null)));
                $time = AuditSheet::date($entry->created_at);
                $age = $date !== null && $time !== null && $time >= $date ? (int) $time - (int) $date : null;
                $pallet = $box['pallet_number'] ?? $values['pallet_number'] ?? null;
                $location = $box['warehouse_location'] ?? $box['location'] ?? $box['location_code'] ?? null;
                if ($entry->type === 'stock_input' || $entry->type === 'pallet_merged') {
                    $location ??= $values['warehouse_location'] ?? $values['location_code'] ?? null;
                }
                $out = $entry->action === 'completed' && in_array($entry->type, ['stock_withdrawal', 'export_fulfillment'], true);
                $in = in_array($entry->type, ['stock_input', 'pallet_merged', 'export_stock_reservation', 'export_stock_placement'], true)
                    || $entry->action === 'reversed';
                $this->sheet->add([
                    $time ?? 'Tidak tercatat', $reference, AuditLogPresenter::headline($entry), AuditCatalog::SCOPES[AuditCatalog::scope($entry)],
                    $entry->user?->name ?? 'Sistem / tidak tercatat', $pcs, 1, is_scalar($part) ? (string) $part : 'Tidak tercatat',
                    $entry->description, is_scalar($number) ? (string) $number : 'Tidak tercatat', $date ?? 'Tidak tercatat',
                    $age, $box['identity_cycle'] ?? null, $box['from_pallet'] ?? ($out ? $pallet : null),
                    $box['from_location'] ?? ($out ? $location : null), $box['to_pallet'] ?? ($in ? $pallet : null),
                    $box['to_location'] ?? ($in ? $location : null), ! $in && ! $out ? $pallet : null, ! $in && ! $out ? $location : null,
                    AuditSheet::date($box['scanned_at'] ?? null), $box['scanner'] ?? null, $values['customer_name'] ?? $data['customer_name'] ?? null,
                    $box['owner_customer'] ?? $box['owner_customer_name'] ?? null, AuditSheet::date($box['reserved_at'] ?? null),
                    AuditSheet::date($box['picking_verified_at'] ?? null), AuditSheet::date($box['placed_at'] ?? null),
                    $box['replacement_box_number'] ?? $box['new_box_number'] ?? null,
                    $term !== '' && is_scalar($number) && mb_stripos((string) $number, $term) !== false ? 'ID Box cocok' : null,
                    $entry->activity_key, $entry->id,
                ]);
            }
        }

        $boxTotal = $data['total_box_quantity'] ?? $data['total_boxes'] ?? $data['box_count'] ?? $data['box_quantity'] ?? null;
        $pcsTotal = $data['total_pcs_quantity'] ?? $data['total_pcs'] ?? ($count ? null : ($data['pcs_quantity'] ?? null));
        $boxCount = is_numeric($boxTotal) ? (int) $boxTotal : ($count ?: null);
        $quantity = is_numeric($pcsTotal) ? (int) $pcsTotal : ($count && $complete && $boxCount === $count ? $sum : null);

        return [$boxCount, $quantity];
    }
}
