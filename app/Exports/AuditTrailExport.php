<?php

namespace App\Exports;

use App\Services\AuditTrailActivities;
use App\Support\AuditCatalog;
use App\Support\AuditLogPresenter;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

class AuditTrailExport extends TextSafeExport implements FromCollection, WithHeadings, WithStyles, ShouldAutoSize
{
    protected $auditLogs;
    protected $groupEndRows = [];
    public function __construct($auditLogs = null)
    {
        $this->auditLogs = $auditLogs;
    }

    public function collection()
    {
        $this->groupEndRows = [];

        return collect($this->rows($this->auditLogs, true));
    }

    public function stream(Builder $query, bool $search = false): array
    {
        return [
            'title' => 'Audit Trail', 'headings' => $this->headings(),
            'widths' => [12, 10, 25, 25, 24, 12, 12, 20, 48, 24, 16, 22, 18, 22, 22, 16, 24, 18, 19, 42],
            'rows' => $this->streamRows($query, $search),
        ];
    }

    private function streamRows(Builder $query, bool $search): Generator
    {
        $query = (clone $query)->select(['id', 'type', 'action', 'model', 'model_id', 'user_id', 'description', 'created_at', 'new_values', 'old_values'])
            ->with('user:id,name');
        $batches = $search ? $this->searchBatches($query) : ReportCursor::newestBatches($query, 'created_at');
        foreach ($batches as $logs) {
            yield from $this->rows($logs);
        }
    }

    private function searchBatches(Builder $query): Generator
    {
        $spool = new \SplTempFileObject(262144);
        $ordered = (clone $query)->withoutEagerLoads()->select('id')->reorder('created_at', 'desc')->orderByDesc('id');
        $remaining = 0;
        foreach (ReportCursor::rows($ordered->toBase()) as $row) {
            $line = $row->id."\n";
            if ($spool->fwrite($line) !== strlen($line)) {
                throw new \RuntimeException('Could not stage filtered audit records.');
            }
            $remaining++;
        }

        $spool->rewind();
        while ($remaining > 0) {
            $ids = [];
            $size = min(500, $remaining);
            for ($index = 0; $index < $size; $index++) {
                $ids[] = trim($spool->fgets());
            }
            $logs = $query->getModel()->newQuery()->select($query->getQuery()->columns)
                ->with('user:id,name')->whereKey($ids)->get()->keyBy('id');
            yield collect($ids)->map(fn ($id) => $logs[$id]);
            $remaining -= $size;
        }
    }

    private function rows(iterable $logs, bool $trackGroupRows = false): Generator
    {
        $currentRow = 2;
        $logs = collect($logs);
        $keys = app(AuditTrailActivities::class)->exportKeys($logs);

        foreach ($logs as $log) {
            $new = $log->getNewValuesArray();
            $old = $log->getOldValuesArray();
            $values = (is_array($new) ? $new : []) + (is_array($old) ? $old : []);
            $boxes = is_array($values['boxes'] ?? null) ? array_values(array_filter($values['boxes'], 'is_array')) : [];
            $scope = AuditCatalog::SCOPES[AuditCatalog::scope($log)];
            $process = AuditCatalog::PROCESSES[AuditCatalog::process($log)] ?? 'Riwayat lainnya';
            $reference = is_scalar($values['delivery_order_id'] ?? null) ? 'DO #'.$values['delivery_order_id']
                : ($values['plan_code'] ?? $values['reference'] ?? $values['batch_reference'] ?? '');
            // Use only this transaction's snapshot. A pallet may now contain entirely different stock.
            foreach ($boxes ?: [[]] as $index => $box) {
                $data = $box + $values;
                $dates = $boxes ? $box : ($log->type === 'stock_input' ? [] : $values);
                $pcs = $boxes ? ($box['pcs_quantity'] ?? null) : ($values['pcs_quantity'] ?? $values['total_pcs_quantity'] ?? $values['total_pcs'] ?? null);
                $count = $boxes ? 1 : ($values['box_quantity'] ?? $values['box_count'] ?? $values['total_boxes'] ?? $values['total_box_quantity'] ?? null);
                $part = $data['part_number'] ?? null;
                if ($part === null && is_array($data['part_numbers'] ?? null)) {
                    $part = implode(', ', array_filter($data['part_numbers'], 'is_scalar'));
                }
                $row = [
                    'Tanggal' => $log->created_at?->format('d/m/Y') ?? '',
                    'Waktu' => $index === 0 ? ($log->created_at?->format('H:i:s') ?? '') : '',
                    'Tipe Aksi' => $index === 0 ? $this->getTypeLabel($log->type) : '',
                    'Status' => $index === 0 ? AuditLogPresenter::actionLabel($log->action) : '',
                    'Operator' => $index === 0 ? ($log->user?->name ?? 'Sistem / tidak tercatat') : '',
                    'Qty (PCS)' => is_numeric($pcs) ? (int) $pcs : null,
                    'Qty (Box)' => is_numeric($count) ? (int) $count : null,
                    'Part Number' => $part ?? '-',
                    'Keterangan' => $index === 0 ? ($log->description ?? '-') : '',
                    'Lokasi Simpan' => $data['warehouse_location'] ?? $data['location'] ?? $data['to_location'] ?? $data['location_code'] ?? '-',
                    'ID Box' => $data['box_number'] ?? $data['source_box_number'] ?? '',
                    'Tanggal FIFO' => $dates['first_received_at'] ?? $dates['original_first_received_at'] ?? $dates['original_stored_at'] ?? $dates['stored_at'] ?? '',
                    'Pallet' => $data['pallet_number'] ?? $data['to_pallet'] ?? '',
                    'Scan final' => $data['scanned_at'] ?? '',
                    'Petugas scan' => $data['scanner'] ?? '',
                    'Lingkup' => $scope, 'Proses' => $process,
                    'Nomor audit' => $log->id, 'Referensi' => $reference,
                    'ID aktivitas' => $keys->get($log->id, $log->id ? 'record:'.$log->id : ''),
                ];
                yield array_map(fn ($value) => is_scalar($value) ? $value : '', $row);
                $currentRow++;
            }
            if ($trackGroupRows) {
                $this->groupEndRows[] = $currentRow - 1;
            }
        }
    }

    public function headings(): array
    {
        return [
            'Tanggal',
            'Waktu',
            'Tipe Aksi',
            'Status',
            'Operator',
            'Qty (PCS)',
            'Qty (Box)',
            'Part Number',
            'Keterangan',
            'Lokasi Simpan',
            'ID Box', 'Tanggal FIFO', 'Pallet', 'Scan final', 'Petugas scan', 'Lingkup', 'Proses', 'Nomor audit', 'Referensi', 'ID aktivitas',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $lastRow = max(2, end($this->groupEndRows) ?: 2);

        // Apply borders to all cells
        $sheet->getStyle('A1:T' . $lastRow)->applyFromArray([
            'border' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000'],
                ],
            ],
        ]);

        // Header styling
        $sheet->getStyle('1:1')->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '0C7779'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);

        // Data rows styling
        $sheet->getStyle('2:' . $lastRow)->applyFromArray([
            'alignment' => [
                'vertical' => Alignment::VERTICAL_TOP,
                'wrapText' => true,
            ],
        ]);

        // Set column widths
        $sheet->getColumnDimension('A')->setWidth(12);  // Tanggal
        $sheet->getColumnDimension('B')->setWidth(10);  // Waktu
        $sheet->getColumnDimension('C')->setWidth(15);  // Tipe Aksi
        $sheet->getColumnDimension('D')->setWidth(12);  // Status
        $sheet->getColumnDimension('E')->setWidth(15);  // Operator
        $sheet->getColumnDimension('F')->setWidth(10);  // Qty (PCS)
        $sheet->getColumnDimension('G')->setWidth(10);  // Qty (Box)
        $sheet->getColumnDimension('H')->setWidth(15);  // Part Number
        $sheet->getColumnDimension('I')->setWidth(25);  // Keterangan
        $sheet->getColumnDimension('J')->setWidth(20);  // Lokasi Simpan

        // Apply thicker border di akhir setiap group/aksi
        foreach ($this->groupEndRows as $row) {
            $sheet->getStyle('A' . $row . ':T' . $row)->applyFromArray([
                'border' => [
                    'bottom' => [
                        'borderStyle' => Border::BORDER_MEDIUM,
                        'color' => ['rgb' => '000000'],
                    ],
                ],
            ]);
        }

        // Freeze header row
        $sheet->freezePane('A2');

        // Tidak perlu nambah row numbers lagi karena sudah hapus kolom 'No'

        return [];
    }

    private function getTypeLabel($type)
    {
        return match($type) {
            'stock_input' => 'Input Stok',
            'stock_withdrawal' => 'Ambil Stok',
            'delivery_pickup' => 'Pengiriman',
            'export_fulfillment' => 'Pemenuhan Permintaan Ekspor',
            'delivery_redo' => 'Redo Delivery',
            'expired_box' => 'Penanganan Box Expired',
            'not_full_box' => 'Box Not Full',
            'delivery_pick' => 'Picking Delivery',
            'delivery_issue' => 'Issue Scan Delivery',
            'master_location' => 'Master Lokasi',
            'master_part' => 'Master Part',
            'user_management' => 'Kelola User',
            'profile' => 'Profil Pengguna',
            'role_feature_access' => 'Hak Akses Role',
            default => AuditLogPresenter::typeLabel($type),
        };
    }
}

