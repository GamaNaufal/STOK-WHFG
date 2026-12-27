<?php

namespace App\Exports;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditCatalog;
use App\Support\AuditLogPresenter;
use Generator;

/** One report definition for both direct downloads and private queue jobs. */
final class AuditTrailWorkbook
{
    public function __construct(private readonly AuditActivityReader $reader) {}

    public function sheets(array $filters, User $owner): Generator
    {
        $summary = new AuditWorkbookSummary;
        $boxes = new AuditBoxReport;
        $fifo = new AuditFifoReport;
        $activities = new AuditSheet('02 Daftar Aktivitas', [
            'Waktu aktivitas' => 23, 'Petugas' => 23, 'Lingkup' => 13, 'Proses' => 23, 'Aktivitas' => 37, 'Referensi' => 22,
            'Customer' => 26, 'Nomor part' => 24, 'Box terkait' => 14, 'PCS terkait' => 15, 'Dampak / keterangan' => 55, 'Pemeriksaan' => 42,
            'ID aktivitas' => 34, 'Nomor audit utama' => 17, 'Jumlah catatan' => 14,
        ], ['Waktu aktivitas'], ['Customer', 'Nomor part', 'Box terkait', 'PCS terkait', 'Pemeriksaan'], ['Pemeriksaan' => [
            'Sesuai aturan FIFO dan daftar picking' => 'positive', 'Data pembanding terbatas' => 'neutral',
            'Perlu ditinjau, pengeluaran berbeda dari daftar picking' => 'attention',
        ]]);
        $changes = new AuditSheet('05 Perubahan Data', [
            'Waktu aktivitas' => 23, 'Petugas' => 23, 'Aktivitas' => 34, 'Referensi' => 21, 'Objek' => 23, 'Informasi' => 28,
            'Sebelum' => 32, 'Sesudah' => 32, 'Selisih' => 13, 'Satuan' => 12, 'Alasan / catatan' => 48, 'Dampak' => 45,
            'ID aktivitas' => 33, 'Nomor audit' => 15,
        ], ['Waktu aktivitas'], ['Selisih', 'Satuan', 'Dampak']);
        $process = new AuditSheet('06 Rincian Proses', [
            'Waktu aktivitas' => 23, 'Petugas' => 23, 'Proses' => 23, 'Aktivitas' => 34, 'Referensi' => 22,
            'Informasi' => 34, 'Nilai / rincian' => 76, 'ID aktivitas' => 33, 'Nomor audit' => 15,
        ], ['Waktu aktivitas']);
        $references = new AuditSheet('07 Referensi Audit', [
            'Nomor audit' => 16, 'ID aktivitas' => 35, 'Waktu catatan' => 23, 'Petugas' => 22, 'Jenis aktivitas' => 30,
            'Aksi' => 30, 'Referensi' => 22, 'Keterangan asli' => 68, 'Kaitan filter' => 25,
            'Kode jenis' => 29, 'Kode aksi' => 27, 'Objek' => 25, 'ID objek' => 16,
        ], ['Waktu catatan'], [], ['Kaitan filter' => ['Konteks satu kegiatan' => 'neutral']]);

        $term = (string) ($filters['q'] ?? '');
        foreach ($this->reader->read($filters) as [$log, $entries, $subject, $start, $reservations]) {
            $data = AuditLogPresenter::normalize($subject->new_values) + AuditLogPresenter::normalize($subject->old_values);
            $detail = AuditLogPresenter::presentActivity($log, $entries);
            $label = AuditLogPresenter::headline($log);
            $scope = AuditCatalog::SCOPES[AuditCatalog::scope($log)];
            $group = AuditCatalog::PROCESSES[AuditCatalog::process($log)] ?? 'Riwayat lainnya';
            $actor = $log->user?->name ?? 'Sistem / tidak tercatat';
            $time = AuditSheet::date($log->created_at) ?? 'Tidak tercatat';
            $reference = $this->reference($subject, $data);
            $id = $log->activity_key;
            $review = $fifo->append($subject, $start, $reservations, $data, $reference, $term);
            [$count, $pcs] = $boxes->append($entries, $subject, $data, $reference, $term, $summary);
            $summary->record($subject, $data, $group, $count, $pcs, $review['status'] ?? null);
            $part = $entries->count() === 1 || isset($data['part_numbers']) ? $data['part_number'] ?? null : null;
            $activities->add([$time, $actor, $scope, $group, $label, $reference, $data['customer_name'] ?? null, $part, $count, $pcs,
                $detail['insight'] ?? $detail['description'] ?? $log->description ?? 'Tidak tercatat', $review['status'] ?? null,
                $id, $log->id, $entries->count()]);

            foreach ($entries as $entry) {
                $match = match (true) {
                    $entry->in_filter && $entry->matches_search => 'Dalam filter',
                    $term !== '' && $entry->matches_search => 'Cocok kata pencarian',
                    $term !== '' && $entry->in_filter => 'Cocok filter lainnya',
                    default => 'Konteks satu kegiatan',
                };
                $references->add([$entry->id, $id, AuditSheet::date($entry->created_at) ?? 'Tidak tercatat',
                    $entry->user?->name ?? 'Sistem / tidak tercatat', AuditLogPresenter::typeLabel($entry->type),
                    AuditLogPresenter::actionLabel($entry->action), $reference, $entry->description,
                    $match, $entry->type, $entry->action, $entry->model, $entry->model_id]);
            }

            // Only the presenter's allow-listed business fields may enter the workbook.
            $object = $data['box_number'] ?? $data['source_box_number'] ?? $data['pallet_number'] ?? $data['part_number']
                ?? $data['role'] ?? $data['name'] ?? $subject->model;
            $reason = $data['reason'] ?? $data['notes'] ?? $subject->description;
            foreach ($detail['changes'] as $change) {
                [$before, $after, $delta, $unit] = $this->difference($change);
                $impact = match (true) {
                    $unit === 'PCS' => sprintf('Perubahan jumlah %+d PCS', $delta),
                    $unit === 'box' => sprintf('Perubahan jumlah %+d box', $delta),
                    default => $detail['insight'] ?? null,
                };
                $changes->add([$time, $actor, $label, $reference, $object, $change['label'], $before, $after, $delta, $unit,
                    $reason, $impact, $id, $subject->id]);
            }
            $context = [$time, $actor, $group, $label, $reference];
            foreach ($detail['facts'] as $fact) {
                if (in_array($fact['label'], ['ID Box', 'Nomor part', 'Customer', 'Delivery order', 'Kode rencana delivery',
                    'Jumlah PCS', 'Jumlah box', 'Total PCS', 'Total box', 'Referensi'], true)) {
                    continue;
                }
                $value = $fact['value'];
                if (in_array($fact['label'], ['Izin ditambahkan', 'Izin dicabut'], true) && $value !== 'Tidak ada') {
                    $added = $fact['label'] === 'Izin ditambahkan';
                    $changes->add([$time, $actor, $label, $reference, $object, $fact['label'], $added ? 'Tidak ada' : $value,
                        $added ? $value : 'Tidak ada', null, null, $reason, null, $id, $subject->id]);
                }
                if (preg_match('/^(Box |Scan |Seluruh scan)/', $fact['label']) && is_numeric($value)) {
                    $value = (int) $value;
                }
                $process->add([...$context, $fact['label'], $value, $id, $subject->id]);
            }
            foreach (array_merge($detail['tables'], $review['tables'] ?? []) as $table) {
                if (isset($table['evidence'])) {
                    $line = $table['evidence'];
                    $selected = array_filter($line['rows'], fn ($row) => $row['decision'] === 'selected');
                    $summary->part($line['part_number']);
                    $text = $line['eligible'].' kandidat memenuhi syarat. '.count($selected).' box dipilih untuk '.$line['required'].' PCS.';
                    $dates = array_column($line['rows'], 'stored_at');
                    $chosen = array_column($selected, 'stored_at');
                    if ($review['tone'] !== 'is-neutral' && $dates && $chosen) {
                        $text .= "\nTanggal tertua dalam pembanding ".min($dates).".\nTanggal tertua yang dipilih ".min($chosen).'.';
                    }
                    if (isset($table['shipped'])) {
                        $text .= "\nKeluar sesuai ID ".$table['shipped'].' PCS. Selisih '.($table['shipped'] - $line['required']).' PCS.';
                    }
                    $process->add([...$context, 'FIFO part '.$line['part_number'], $text, $id, $subject->id]);
                    continue;
                }
                if (str_starts_with($table['title'], 'Rincian box ')) {
                    continue;
                }
                foreach ($table['rows'] as $row) {
                    $fields = [];
                    foreach ($table['columns'] as $i => $column) {
                        $fields[] = $column.' — '.($row[$i] ?? 'Tidak tercatat');
                    }
                    $process->add([...$context, $table['title'], implode("\n", $fields), $id, $subject->id]);
                }
            }
        }

        yield $summary->sheet($filters, $owner, $activities->count, $references->count, $fifo);
        yield $activities->sheet();
        foreach ([$boxes->sheet, $fifo->sheet, $changes, $process] as $optional) {
            if ($optional->count) {
                yield $optional->sheet();
            }
        }
        yield $references->sheet();
    }

    private function reference(AuditLog $log, array $data): string
    {
        $order = $data['delivery_order_id'] ?? ($log->model === 'DeliveryOrder' ? $log->model_id : null);
        if (is_numeric($order)) {
            return 'DO #'.$order;
        }
        if ($log->type === 'export_receiving_batch' && $log->model_id) {
            return 'TRX-'.$log->model_id;
        }
        foreach (['plan_code', 'reference', 'batch_reference', 'activity_reference', 'recommendation_transaction', 'box_number', 'pallet_number'] as $key) {
            if (is_scalar($data[$key] ?? null) && $data[$key] !== '') {
                return (string) $data[$key];
            }
        }

        return '#'.$log->id;
    }

    private function difference(array $change): array
    {
        ['before' => $before, 'after' => $after, 'label' => $label] = $change;
        if (str_contains($label, 'PCS') || str_starts_with($label, 'Jumlah box')) {
            $a = str_replace('.', '', $before);
            $b = str_replace('.', '', $after);
            if (is_numeric($a) && is_numeric($b)) {
                return [(int) $a, (int) $b, (int) $b - (int) $a, str_contains($label, 'PCS') ? 'PCS' : 'box'];
            }
        }
        if (preg_match('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}:\d{2}$/D', $before) && preg_match('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}:\d{2}$/D', $after)) {
            $a = \DateTimeImmutable::createFromFormat('!d/m/Y H:i:s', $before);
            $b = \DateTimeImmutable::createFromFormat('!d/m/Y H:i:s', $after);
            if ($a && $b) {
                return [$a, $b, (int) $a->setTime(0, 0)->diff($b->setTime(0, 0))->format('%r%a'), 'hari'];
            }
        }

        return [$before, $after, null, null];
    }
}
