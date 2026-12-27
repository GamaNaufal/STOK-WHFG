<?php

namespace App\Exports;

use App\Models\AuditLog;
use App\Support\AuditPickingReview;
use Generator;
use Illuminate\Support\Collection;

/** Only use the candidates saved at the time of selection. Re-reading today's inventory would change history. */
final class AuditFifoReport
{
    public readonly AuditSheet $sheet;
    private array $counts = [];
    private bool $localComparisons = false;
    private bool $exportAllocations = false;

    public function __construct()
    {
        $this->sheet = new AuditSheet('04 Analisis FIFO', [
            'Referensi' => 20, 'Tahap' => 19, 'Nomor part' => 21, 'Urutan evaluasi' => 13,
            'ID Box' => 17, 'Tanggal FIFO' => 23, 'PCS box' => 11, 'Keputusan' => 19, 'Alasan sistem' => 65,
            'Prioritas / sumber' => 25, 'Kebutuhan PCS' => 15, 'Sisa sebelum (PCS)' => 15, 'Sisa sesudah (PCS)' => 15,
            'Hasil pencocokan' => 34, 'Pallet' => 18, 'Lokasi' => 17, 'Waktu scan final' => 23,
            'Target per part di pallet RD (box)' => 24, 'Target PCS per box' => 18,
            'Waktu aktivitas' => 23, 'ID aktivitas' => 33, 'Nomor audit bukti' => 16, 'Kaitan pencarian' => 19,
        ], ['Tanggal FIFO', 'Waktu scan final', 'Waktu aktivitas'], [
            'Waktu scan final', 'Kaitan pencarian', 'Kebutuhan PCS', 'Sisa sebelum (PCS)', 'Sisa sesudah (PCS)', 'Urutan evaluasi',
            'Target per part di pallet RD (box)', 'Target PCS per box', 'Hasil pencocokan', 'Pallet', 'Lokasi', 'Nomor audit bukti',
        ], [
            'Keputusan' => ['Dipilih' => 'positive', 'Dilewati' => 'attention', 'Tidak tercatat' => 'neutral'],
            'Hasil pencocokan' => ['Diambil sesuai daftar' => 'positive', 'Data pengeluaran berbeda' => 'attention',
                'Tidak ada di pengeluaran' => 'attention', 'Di luar daftar' => 'attention'],
        ]);
    }

    public function summary(): Generator
    {
        if ($this->localComparisons) {
            yield ['FIFO Lokal', 'Urutan evaluasi per part', 'Alokasi DO lalu stok bebas',
                'Dalam setiap kelompok, sistem mengurutkan box dari tanggal masuk terlama lalu ID internal. Urutan scan final bisa berbeda.'];
            yield ['FIFO Lokal', 'Pemenuhan kebutuhan', 'Kombinasi box utuh',
                'Box dapat dilewati jika isinya melebihi kebutuhan atau sisanya tidak bisa dipenuhi tepat. Lihat kolom Alasan sistem di Analisis FIFO.'];
        }
        if ($this->exportAllocations) {
            yield ['FIFO Ekspor', 'Dasar alokasi RD', 'Penerimaan pertama',
                'Lihat sumber stok, part dan PCS per box saat reservasi. Posisi alokasi hanya berlaku untuk kebutuhan pallet tersebut. Riwayat kandidat lain bisa tidak tersedia.'];
        }
        foreach ($this->counts as $stage => $counts) {
            foreach ($counts as $reason => $count) {
                yield [$stage, $reason, $count, 'Keputusan per box yang tercatat pada tahap ini. Rencana dan realisasi dihitung terpisah.'];
            }
        }
    }

    private function count(string $stage, string $reason): void
    {
        $this->counts[$stage][$reason] = ($this->counts[$stage][$reason] ?? 0) + 1;
    }

    public function append(AuditLog $log, ?AuditLog $start, Collection $reservations, array $data, string $reference, string $term): ?array
    {
        $reservation = $log->type === 'export_stock_reservation' && $log->action === 'reserved';
        $review = AuditPickingReview::for($log, $start);
        if (! $review && ! $reservation) {
            return null;
        }
        $planning = $log->type === 'delivery_pick' && $log->action === 'started';
        $export = $reservation || $log->type === 'export_fulfillment';
        $limited = ($review['tone'] ?? '') === 'is-neutral';
        if ($limited) {
            $review['status'] = 'Data pembanding terbatas';
        }
        $stage = $export ? ($reservation ? 'Alokasi RD' : 'Pengeluaran RD') : ($planning ? 'Rencana picking' : 'Pengeluaran Lokal');
        $boxes = $reservation ? [$data] : array_values(array_filter((array) ($data['boxes'] ?? []), 'is_array'));
        $actual = collect($boxes)->keyBy(fn ($box, $key) => is_numeric($box['box_id'] ?? null) ? $box['box_id'] : 'unknown-'.$key);
        $tail = fn ($number, $evidence) => [AuditSheet::date($log->created_at), $log->activity_key, $evidence,
            $term !== '' && is_scalar($number) && mb_stripos((string) $number, $term) !== false ? 'ID Box cocok' : null];

        $hasEvidence = false;
        foreach ($review['tables'] ?? [] as $table) {
            if (! isset($table['evidence'])) {
                continue;
            }
            $hasEvidence = true;
            $this->localComparisons = true;
            $line = $table['evidence'];
            foreach (array_values($line['rows']) as $index => $row) {
                $selected = $row['decision'] === 'selected';
                $remaining = (int) $row['remaining'];
                $pcs = (int) $row['pcs_quantity'];
                $left = $selected ? $remaining - $pcs : $remaining;
                $decision = $selected ? 'Dipilih' : 'Dilewati';
                $priority = $row['assigned'] ? 'Alokasi DO' : 'Stok bebas';
                $result = $table['rows'][$index][6];
                $reason = $selected
                    ? ($row['assigned'] ? 'Alokasi DO didahulukan. ' : 'Mengikuti urutan FIFO stok bebas. ')
                        .($left === 0 ? "Isi {$pcs} PCS menutup tepat sisa kebutuhan."
                            : "Setelah mengambil {$pcs} PCS, sisa {$left} PCS dapat dipenuhi dengan box utuh berikutnya.")
                    : $result;
                $category = match ($row['decision']) {
                    'selected' => 'Dipilih dari '.mb_strtolower($priority),
                    'combination' => 'Dilewati karena kombinasi PCS',
                    'oversize' => 'Isi melebihi sisa kebutuhan',
                    'assignment' => 'Kebutuhan dipenuhi alokasi DO',
                };
                if ($limited) {
                    $reason = 'Keputusan tercatat, tetapi data pembanding tidak lengkap atau tidak konsisten.';
                } else {
                    $this->count($stage, $category);
                }
                $box = $selected ? $actual->pull($row['box_id']) : null;
                $this->sheet->add([
                    $reference, $stage, (string) $line['part_number'], $index + 1, (string) $row['box_number'],
                    AuditSheet::date($row['stored_at'] ?? null) ?? 'Tidak tercatat', $pcs, $decision, $reason, $priority,
                    (int) $line['required'], $remaining, $left, $selected && ! $planning ? $result : null,
                    $row['pallet_number'] ?? null, $row['warehouse_location'] ?? null, AuditSheet::date($box['scanned_at'] ?? null),
                    null, null, ...$tail($row['box_number'], $planning ? $log->id : $start?->id),
                ]);
            }
        }

        // Historical transactions may have the shipped labels but no original comparison set.
        $remainingBoxes = $hasEvidence ? $actual->all() : $boxes;
        foreach ($remainingBoxes ?: ($hasEvidence ? [] : [[]]) as $box) {
            $number = $box['box_number'] ?? $data['box_number'] ?? null;
            $reason = $hasEvidence ? 'Box tercatat keluar tetapi tidak ada dalam pilihan awal.' : ($review['message'] ?? '');
            $result = $hasEvidence ? 'Di luar daftar' : null;
            $source = $box['owner_customer'] ?? null;
            $position = $evidence = null;
            $allocation = [];
            $decision = $hasEvidence ? 'Keluar' : 'Tidak tercatat';
            if ($export) {
                $this->exportAllocations = true;
                $evidence = $reservation ? $log : $this->reservation($log, $box, $reservations);
                if ($evidence) {
                    $allocation = $evidence->getNewValuesArray();
                    $source = $allocation['owner_customer_name'] ?? $source;
                    $position = $allocation['allocation_position'] ?? null;
                    [$decision, $reason] = $this->allocationReason($allocation);
                    $this->count($stage, match ($decision) {
                        'Manual' => 'Pengganti dipilih manual',
                        'Dipilih' => 'Dipilih otomatis',
                        default => 'Reservasi tanpa urutan kandidat',
                    });
                } else {
                    $reason = 'Box keluar untuk RD. Alasan pemilihan tidak tercatat untuk reservasi ini. ';
                    if (($box['automatic_general_stock'] ?? false) === true) {
                        $reason .= 'Sumber yang tercatat adalah stok umum otomatis.';
                    }
                }
                $result = $reservation ? 'Reservasi' : 'Tercatat keluar';
            }
            $this->sheet->add([
                $reference, $stage, $box['part_number'] ?? $data['part_number'] ?? null, $position, $number ?? 'Tidak tercatat',
                AuditSheet::date($box['first_received_at'] ?? $box['stored_at'] ?? null) ?? 'Tidak tercatat',
                $box['pcs_quantity'] ?? null, $decision, $reason, $source, null, null, null, $result,
                $box['pallet_number'] ?? null, $box['warehouse_location'] ?? $box['location_code'] ?? null,
                AuditSheet::date($box['scanned_at'] ?? null), $allocation['required_boxes'] ?? null,
                $allocation['required_pcs_per_box'] ?? null, ...$tail($number, $evidence?->id),
            ]);
        }

        return $review ?? ['status' => 'Reservasi stok Ekspor', 'tables' => []];
    }

    private function reservation(AuditLog $log, array $box, Collection $reservations): ?AuditLog
    {
        if (! is_numeric($box['box_id'] ?? null) || ! is_numeric($box['commitment_id'] ?? null) || ! $log->model_id) {
            return null;
        }

        return $reservations->get($box['box_id'])?->first(function (AuditLog $record) use ($log, $box) {
            $values = $record->getNewValuesArray();

            return $record->id < $log->id && ($values['commitment_id'] ?? null) === $box['commitment_id']
                && ($values['delivery_id'] ?? null) === $log->model_id
                && ($values['identity_cycle'] ?? null) === ($box['identity_cycle'] ?? null)
                && ($values['box_number'] ?? null) === ($box['box_number'] ?? null);
        });
    }

    private function allocationReason(array $data): array
    {
        if (($data['selection_mode'] ?? null) === 'manual') {
            return ['Manual', 'Box pengganti dipilih secara manual untuk kebutuhan pallet RD.'];
        }
        if (($data['selection_mode'] ?? null) !== 'automatic' || ! isset($data['allocation_position'])) {
            return ['Reservasi', 'Reservasi tercatat. Urutan pemilihan kandidat tidak tersedia.'];
        }
        $source = match ($data['automatic_stock_source'] ?? null) {
            'customer_then_general' => 'Stok customer didahulukan, kemudian stok umum.',
            'customer' => 'Menggunakan stok customer.',
            'general' => 'Menggunakan stok umum.',
            default => 'Mengikuti aturan sumber stok RD.',
        };

        return ['Dipilih', "Part dan PCS per box sesuai kebutuhan pallet. {$source} Urutan mengikuti waktu penerimaan pertama lalu ID internal."];
    }
}
