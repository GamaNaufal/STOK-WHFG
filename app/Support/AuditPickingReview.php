<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Services\DeliveryPickingPlanner;
use Carbon\CarbonImmutable;

/** Compare the locked picklist with the immutable withdrawal, never with the current Box model. */
final class AuditPickingReview
{
    public static function for(AuditLog $log, ?AuditLog $start): ?array
    {
        if ($log->type === 'export_fulfillment' && $log->action === 'completed') {
            return self::exportReview($log);
        }
        if (in_array($log->type, ['delivery_pick', 'delivery_pickup'], true) && $log->action === 'completed') {
            return self::unknown('Riwayat penyelesaian ini tidak memuat daftar box yang keluar untuk dicocokkan dengan daftar picking.');
        }

        $planning = $log->type === 'delivery_pick' && $log->action === 'started';
        if (! $planning && ! ($log->type === 'stock_withdrawal' && $log->action === 'completed')) {
            return null;
        }
        $before = ($planning ? $log : $start)?->getNewValuesArray();
        $snapshot = $log->getNewValuesArray();
        $lines = $before['fifo'] ?? null;
        if (! is_array($lines) || ! $lines || empty($before['delivery_order_id'])
            || ($snapshot['delivery_order_id'] ?? null) !== $before['delivery_order_id']) {
            return self::unknown('Riwayat ini tidak memuat pembanding saat picking dimulai. Tanggal dan lokasi stok saat ini tidak dipakai untuk menilai transaksi lama.');
        }

        $actual = [];
        $missing = false;
        $mismatch = false;
        if (! $planning) {
            if (! is_array($snapshot['boxes'] ?? null) || empty($snapshot['boxes'])) {
                return self::unknown('Rincian pengeluaran per box tidak tercatat.');
            }
            foreach ($snapshot['boxes'] as $item) {
                if (! isset($item['box_id'], $item['box_number'], $item['identity_cycle'], $item['stored_at'], $item['pcs_quantity'], $item['part_number'])
                    || ! is_numeric($item['box_id']) || ! is_numeric($item['pcs_quantity'])) {
                    return self::unknown('Identitas atau tanggal FIFO per box saat stok keluar tidak lengkap.');
                }
                $actual[$item['box_id']] = $item;
            }
            $missing = ! isset($snapshot['total_pcs_quantity'], $snapshot['total_box_quantity']);
            $mismatch = count($actual) !== count($snapshot['boxes'])
                || count($actual) !== (int) ($snapshot['total_box_quantity'] ?? 0)
                || array_sum(array_column($actual, 'pcs_quantity')) !== (int) ($snapshot['total_pcs_quantity'] ?? 0);
        }

        $tables = [];
        $selectedCount = 0;
        $skipped = 0;
        foreach ($lines as $line) {
            if (! is_scalar($line['part_number'] ?? null) || ! is_numeric($line['required'] ?? null) || ! is_numeric($line['eligible'] ?? null)
                || ! is_array($line['rows'] ?? null) || ! $line['rows'] || ($line['compared'] ?? null) !== count($line['rows'])) {
                return self::unknown('Data pembanding per part tidak lengkap.');
            }
            $rows = $styles = [];
            $candidates = $selection = [];
            $previous = null;
            $selected = $shipped = 0;
            $required = (int) $line['required'];
            foreach ($line['rows'] as $row) {
                if (! isset($row['box_id'], $row['identity_cycle'], $row['box_number'], $row['pcs_quantity'], $row['decision'], $row['assigned'], $row['remaining'])
                    || ! is_numeric($row['box_id']) || ! is_scalar($row['box_number']) || ! is_bool($row['assigned'])
                    || ! is_numeric($row['pcs_quantity']) || (int) $row['pcs_quantity'] <= 0 || isset($candidates[$row['box_id']])) {
                    return self::unknown('Catatan pemilihan box tidak lengkap.');
                }
                $qty = (int) $row['pcs_quantity'];
                $remaining = (int) $row['remaining'];
                $chosen = $row['decision'] === 'selected';
                $date = self::date($row['stored_at'] ?? null);
                $priority = [(int) ! $row['assigned'], $row['stored_at'] ?? null, (int) $row['box_id']];
                $missing = $missing || $date === null || ($previous !== null && $priority <= $previous);
                $previous = $priority;
                $candidates[$row['box_id']] = (object) ['id' => $row['box_id'], 'pcs_quantity' => $qty];
                $result = match ($row['decision']) {
                    'selected' => 'Dipilih',
                    'assignment' => 'Dilewati, kebutuhan terpenuhi oleh alokasi DO.',
                    'oversize' => "Dilewati, melebihi sisa {$remaining} PCS.",
                    'combination' => 'Dilewati, sisa '.($remaining - $qty).' PCS tidak dapat dipenuhi dengan kombinasi box utuh berikutnya.',
                    default => null,
                };
                if ($result === null || $remaining !== $required - $selected) {
                    return self::unknown('Urutan keputusan tidak lengkap.');
                }

                $box = $actual[$row['box_id']] ?? null;
                if ($chosen) {
                    $selection[] = $row['box_id'];
                    $selectedCount++;
                    $selected += $qty;
                    if (! $planning) {
                        $matches = $box && $box['box_number'] === $row['box_number']
                            && $box['identity_cycle'] === $row['identity_cycle'] && $box['part_number'] === $line['part_number']
                            && (int) $box['pcs_quantity'] === $qty && $box['stored_at'] === ($row['stored_at'] ?? null);
                        if (! $matches) {
                            $mismatch = true;
                            $result = $box ? 'Data pengeluaran berbeda' : 'Tidak ada di pengeluaran';
                        } else {
                            $result = 'Diambil sesuai daftar';
                        }
                        $shipped += (int) ($box['pcs_quantity'] ?? 0);
                        unset($actual[$row['box_id']]);
                    }
                } else {
                    $skipped++;
                }
                $styles[] = $chosen ? 'is-chosen' : 'is-skipped';
                $rows[] = [$row['box_number'], $date ?? 'Tidak tercatat', $qty, $row['assigned'] ? 'Alokasi DO' : 'Stok bebas',
                    is_scalar($row['pallet_number'] ?? null) ? $row['pallet_number'] : 'Tidak tercatat',
                    is_scalar($row['warehouse_location'] ?? null) ? $row['warehouse_location'] : 'Tidak tercatat', $result];
            }
            $missing = $missing || $selected !== $required || count($rows) > $line['eligible'];
            if (! $missing) {
                // The omitted tail cannot improve a valid selection containing only earlier candidates.
                [$replayed] = DeliveryPickingPlanner::selectBoxes(collect($candidates), $required);
                $missing = array_column($replayed, 'id') !== $selection;
            }
            $quantity = $planning ? "Dipilih {$selected} PCS" : "Keluar sesuai ID {$shipped} PCS · Selisih ".($shipped - $required).' PCS';
            $tables[] = ['title' => 'Part '.$line['part_number'].' · Kebutuhan '.$required.' PCS · '.$quantity,
                'caption' => $line['eligible'].' box memenuhi syarat saat picking. Tabel memuat box terpilih dan pembanding sesuai urutan prioritas.',
                'columns' => ['ID Box', 'Tanggal FIFO', 'PCS', 'Prioritas', 'Pallet asal', 'Lokasi asal', 'Keputusan'],
                'rows' => $rows, 'styles' => $styles, 'evidence' => $line, 'shipped' => $planning ? null : $shipped];
        }

        $mismatch = $mismatch || ! empty($actual);
        $missing = $missing || ($before['box_count'] ?? null) !== $selectedCount;
        $status = match (true) {
            $missing => 'FIFO belum dapat diverifikasi',
            $mismatch => 'Perlu ditinjau, pengeluaran berbeda dari daftar picking',
            $planning => 'Dasar pemilihan FIFO saat mulai picking',
            default => 'Sesuai aturan FIFO dan daftar picking',
        };
        $message = $missing ? 'Data pembanding tidak lengkap atau tidak konsisten. ' : '';
        $message .= "Sistem memilih {$selectedCount} box dan melewati {$skipped} pembanding. Alokasi DO didahulukan sebelum stok bebas. Tiap kelompok memakai tanggal masuk lalu ID internal, dengan jumlah PCS tepat. Urutan scan final dapat berbeda.";

        return ['status' => $status, 'tone' => $missing ? 'is-neutral' : ($mismatch ? 'is-warning' : ''), 'message' => $message, 'tables' => $tables];
    }

    private static function exportReview(AuditLog $log): array
    {
        $review = self::unknown('Periksa tanggal penerimaan pertama, pemilik, dan alokasi per box. Penilaian FIFO memerlukan daftar kandidat saat alokasi beserta prioritas RD dan aturan stok customer.');
        $snapshot = $log->getOldValuesArray();
        if (empty($snapshot['items']) || ! is_array($snapshot['items']) || empty($snapshot['boxes']) || ! is_array($snapshot['boxes'])) {
            return $review;
        }
        $parts = [];
        foreach (['items', 'boxes'] as $key) {
            foreach ($snapshot[$key] as $item) {
                if (! is_scalar($item['part_number'] ?? null) || ! is_numeric($item['pcs_quantity'] ?? null)) {
                    return $review;
                }
                $part = $item['part_number'];
                $parts[$part] ??= ['items' => 0, 'boxes' => 0, 'count' => 0];
                $parts[$part][$key] += (int) $item['pcs_quantity'];
                if ($key === 'boxes') {
                    $parts[$part]['count']++;
                }
            }
        }
        $rows = [];
        foreach ($parts as $part => $line) {
            $difference = $line['boxes'] - $line['items'];
            $rows[] = [$part, $line['items'], $line['count'], $line['boxes'], $difference ? sprintf('%+d', $difference) : 'Sesuai'];
        }
        if ($rows) {
            $review['tables'][] = ['title' => 'Kebutuhan RD dan realisasi per part',
                'columns' => ['Nomor part', 'Kebutuhan (PCS)', 'Box keluar', 'Keluar (PCS)', 'Selisih (PCS)'], 'rows' => $rows];
        }

        return $review;
    }

    private static function date(mixed $date): ?string
    {
        try {
            return is_string($date) && $date !== '' ? CarbonImmutable::parse($date)->format('d/m/Y H:i:s') : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function unknown(string $message): array
    {
        return ['status' => 'FIFO belum dapat diverifikasi', 'tone' => 'is-neutral', 'message' => $message, 'tables' => []];
    }
}
