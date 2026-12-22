<?php

namespace App\Exports;

use App\Models\StockInput;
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
    protected $auditLogs;    protected $groupEndRows = []; // Track the last row of each audit log group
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
            'widths' => [12, 10, 25, 25, 24, 12, 12, 20, 48, 24],
            'rows' => $this->streamRows($query, $search),
        ];
    }

    private function streamRows(Builder $query, bool $search): Generator
    {
        $query = (clone $query)->select(['id', 'type', 'action', 'model_id', 'user_id', 'description', 'created_at', 'new_values'])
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

        $stockInputIds = collect($logs)
            ->where('type', 'stock_input')
            ->pluck('model_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $stockInputsById = $stockInputIds->isEmpty()
            ? collect()
            : StockInput::with('pallet.items')
                ->whereIn('id', $stockInputIds)
                ->get()
                ->keyBy('id');
        
        foreach ($logs as $log) {
            // Parse new values
            $newValues = !empty($log->new_values) ? json_decode($log->new_values, true) : [];
            
            // Check if ini batch withdrawal dengan multiple boxes
            if ($log->type === 'stock_withdrawal' && !empty($newValues['boxes']) && is_array($newValues['boxes'])) {
                // Create multiple rows - satu per box
                foreach ($newValues['boxes'] as $index => $box) {
                    yield [
                        'Tanggal' => $log->created_at?->format('d/m/Y') ?? '',
                        'Waktu' => $index === 0 ? ($log->created_at?->format('H:i:s') ?? '') : '',
                        'Tipe Aksi' => $index === 0 ? $this->getTypeLabel($log->type) : '',
                        'Status' => $index === 0 ? AuditLogPresenter::actionLabel($log->action) : '',
                        'Operator' => $index === 0 ? ($log->user?->name ?? 'System') : '',
                        'Qty (PCS)' => (int)($box['pcs_quantity'] ?? 0),
                        'Qty (Box)' => 1,
                        'Part Number' => $box['part_number'] ?? '-',
                        'Keterangan' => $index === 0 ? ($log->description ?? '-') : '',
                        'Lokasi Simpan' => $box['warehouse_location'] ?? '-',
                    ];
                    $currentRow++;
                }
            } elseif ($log->type === 'stock_input' && !empty($newValues['part_numbers']) && is_array($newValues['part_numbers'])) {
                // Stock input dengan multiple part numbers - expand ke multiple rows
                $partNumbers = $newValues['part_numbers'] ?? [];
                
                // Load actual pallet untuk ambil qty per part number
                $stockInput = $stockInputsById->get((int) $log->model_id);
                
                $partQtys = [];
                if ($stockInput && $stockInput->pallet && $stockInput->pallet->items->isNotEmpty()) {
                    // Group items by part_number dan sum qty
                    $itemsByPart = $stockInput->pallet->items->groupBy('part_number');
                    foreach ($itemsByPart as $partNumber => $items) {
                        $partQtys[$partNumber] = [
                            'pcs' => (int)$items->sum('pcs_quantity'),
                            'box' => (int)$items->sum('box_quantity'),
                        ];
                    }
                }
                
                foreach ($partNumbers as $index => $partNumber) {
                    // Ambil qty actual dari grouping, atau fallback ke distribusi
                    $currentPcs = $partQtys[$partNumber]['pcs'] ?? 0;
                    $currentBox = $partQtys[$partNumber]['box'] ?? 0;
                    
                    yield [
                        'Tanggal' => $log->created_at?->format('d/m/Y') ?? '',
                        'Waktu' => $index === 0 ? ($log->created_at?->format('H:i:s') ?? '') : '',
                        'Tipe Aksi' => $index === 0 ? $this->getTypeLabel($log->type) : '',
                        'Status' => $index === 0 ? AuditLogPresenter::actionLabel($log->action) : '',
                        'Operator' => $index === 0 ? ($log->user?->name ?? 'System') : '',
                        'Qty (PCS)' => (int)$currentPcs,
                        'Qty (Box)' => (int)$currentBox,
                        'Part Number' => $partNumber ?? '-',
                        'Keterangan' => $index === 0 ? ($log->description ?? '-') : '',
                        'Lokasi Simpan' => $index === 0 ? ($newValues['warehouse_location'] ?? '-') : '',
                    ];
                    $currentRow++;
                }
            } else {
                // Single row untuk non-batch atau single item
                $detail = $this->extractDetail($log->type, $newValues, $log);
                
                yield [
                    'Tanggal' => $log->created_at?->format('d/m/Y') ?? '',
                    'Waktu' => $log->created_at?->format('H:i:s') ?? '',
                    'Tipe Aksi' => $this->getTypeLabel($log->type),
                    'Status' => AuditLogPresenter::actionLabel($log->action),
                    'Operator' => $log->user?->name ?? 'System',
                    'Qty (PCS)' => (int)($detail['quantity'] ?? 0),
                    'Qty (Box)' => (int)($detail['box_qty'] ?? 0),
                    'Part Number' => $detail['part_number'] ?? '-',
                    'Keterangan' => $log->description ?? '-',
                    'Lokasi Simpan' => $detail['location'] ?? '-',
                ];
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
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $lastRow = $this->auditLogs->count() + 1;

        // Apply borders to all cells
        $sheet->getStyle('A1:J' . $lastRow)->applyFromArray([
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
            $sheet->getStyle('A' . $row . ':J' . $row)->applyFromArray([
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

    private function extractDetail($type, $newValues, $log)
    {
        $detail = [];

        switch ($type) {
            case 'stock_input':
                $detail = [
                    'box_location' => $newValues['pallet_id'] ?? 'Input',
                    'quantity' => (int)($newValues['pcs_quantity'] ?? 0),
                    'box_qty' => (int)($newValues['box_quantity'] ?? 0),
                    'part_number' => $newValues['part_number'] ?? '-',
                    'location' => $newValues['warehouse_location'] ?? '-',
                ];
                break;

            case 'stock_withdrawal':
                // Single withdrawal (legacy)
                $detail = [
                    'box_location' => '-',
                    'quantity' => (int)($newValues['pcs_quantity'] ?? 0),
                    'box_qty' => (int)($newValues['box_quantity'] ?? 0),
                    'part_number' => $newValues['part_number'] ?? '-',
                    'location' => $newValues['warehouse_location'] ?? '-',
                ];
                break;

            case 'delivery_pickup':
                $detail = [
                    'box_location' => 'DO #' . ($newValues['delivery_order_id'] ?? '-'),
                    'quantity' => (int)($newValues['completed_boxes'] ?? 0),
                    'box_qty' => (int)($newValues['total_boxes'] ?? 0),
                    'part_number' => '-',
                    'location' => '-',
                ];
                break;

            case 'delivery_redo':
                $detail = [
                    'box_location' => 'Redo',
                    'quantity' => 0,
                    'box_qty' => 0,
                    'part_number' => '-',
                    'location' => '-',
                ];
                break;

            default:
                $detail = [
                    'box_location' => '-',
                    'quantity' => (int) ($newValues['pcs_quantity'] ?? 0),
                    'box_qty' => (int) ($newValues['box_quantity'] ?? 0),
                    'part_number' => $newValues['part_number'] ?? '-',
                    'location' => $newValues['warehouse_location'] ?? $newValues['location'] ?? '-',
                ];
        }

        return $detail;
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
            default => ucfirst(str_replace('_', ' ', $type)),
        };
    }
}

