<?php

namespace App\Exports;

use Generator;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;

class StockInputExport extends TextSafeExport implements FromCollection, WithHeadings, WithStyles
{
    protected $stockInputs;
    protected $groupEndRows = [];

    public function __construct($stockInputs = null)
    {
        $this->stockInputs = $stockInputs;
    }

    public function collection()
    {
        $this->groupEndRows = [];

        return collect($this->rows($this->stockInputs, true));
    }

    public function stream(iterable $inputs): array
    {
        return ['title' => 'Input Stok', 'headings' => $this->headings(),
            'widths' => [12, 10, 18, 16, 24, 12, 12, 22, 48, 22, 24], 'rows' => $this->rows($inputs)];
    }

    private function rows(iterable $inputs, bool $trackGroupRows = false): Generator
    {
        $currentRow = 2;
        
        foreach ($inputs as $input) {
            $resolvedBoxLabels = collect((array) ($input->box_id_labels ?? []))->filter()->values();
            if ($resolvedBoxLabels->isEmpty()) {
                $resolvedBoxIds = collect((array) ($input->box_ids ?? []))->filter()->values();
                if ($resolvedBoxIds->isEmpty() && $input->relationLoaded('boxes')) {
                    $resolvedBoxIds = $input->boxes->pluck('id')->filter()->values();
                }
                $resolvedBoxLabels = $resolvedBoxIds;
            }
            $boxIdDisplay = $resolvedBoxLabels->isNotEmpty() ? $resolvedBoxLabels->implode(', ') : '-';

            $boxes = collect();
            if ($input->relationLoaded('boxes')) {
                $boxes = $input->boxes;
            }

            $itemsByPart = $boxes->groupBy('part_number');
            
            if ($itemsByPart->isNotEmpty()) {
                $isFirstRow = true;
                foreach ($itemsByPart as $partNumber => $items) {
                    $totalPcsForPart = $items->sum('pcs_quantity');
                    $totalBoxForPart = $items->count();
                    
                    yield [
                        'Tanggal' => $isFirstRow ? $input->stored_at->format('d/m/Y') : '',
                        'Waktu' => $isFirstRow ? $input->stored_at->format('H:i:s') : '',
                        'Tipe Aksi' => $isFirstRow ? 'Input Stok' : '',
                        'Status' => $isFirstRow ? 'Completed' : '',
                        'Operator' => $isFirstRow ? ($input->user?->name ?? 'System') : '',
                        'Qty (PCS)' => (int)$totalPcsForPart,
                        'Qty (Box)' => (int)$totalBoxForPart,
                        'Part Number' => (string) $partNumber,
                        'ID Box' => $isFirstRow ? $boxIdDisplay : '',
                        'Keterangan' => $isFirstRow ? '-' : '',
                        'Lokasi Simpan' => $isFirstRow ? ($input->warehouse_location ?? '-') : '',
                    ];
                    $currentRow++;
                    $isFirstRow = false;
                }
            } else {
                $fallbackPart = collect((array) ($input->part_numbers ?? []))->filter()->implode(', ');
                yield [
                    'Tanggal' => $input->stored_at->format('d/m/Y'),
                    'Waktu' => $input->stored_at->format('H:i:s'),
                    'Tipe Aksi' => 'Input Stok',
                    'Status' => 'Completed',
                    'Operator' => $input->user?->name ?? 'System',
                    'Qty (PCS)' => (int)$input->pcs_quantity,
                    'Qty (Box)' => (int)$input->box_quantity,
                    'Part Number' => $fallbackPart !== '' ? $fallbackPart : '-',
                    'ID Box' => $boxIdDisplay,
                    'Keterangan' => '-',
                    'Lokasi Simpan' => $input->warehouse_location ?? '-',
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
            'ID Box',
            'Keterangan',
            'Lokasi Simpan',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $lastRow = max(2, max($this->groupEndRows ?: [1]));

        // Apply borders to all cells
        $sheet->getStyle('A1:K' . $lastRow)->applyFromArray([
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
        $sheet->getColumnDimension('I')->setWidth(14);  // ID Box
        $sheet->getColumnDimension('J')->setWidth(25);  // Keterangan
        $sheet->getColumnDimension('K')->setWidth(20);  // Lokasi Simpan

        // Apply thicker border di akhir setiap group
        foreach ($this->groupEndRows as $row) {
            $sheet->getStyle('A' . $row . ':K' . $row)->applyFromArray([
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
    }
}
