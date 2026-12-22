<?php

namespace App\Exports;

use App\Services\ShipmentReportService;
use Generator;
use Maatwebsite\Excel\Concerns\{FromGenerator, WithMapping, WithHeadings, WithTitle, WithColumnFormatting, WithCustomValueBinder, WithStyles};
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder, Coordinate};
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ShipmentReportSheet extends DefaultValueBinder implements FromGenerator, WithMapping, WithHeadings, WithTitle, WithColumnFormatting, WithCustomValueBinder, WithStyles
{
    private const DATES = ['occurred_at' => true, 'delivery_deadline' => true, 'started_at' => true,
        'changed_at' => true, 'received_at' => true, 'scanned_at' => true, 'placed_at' => true];
    private const QUANTITIES = ['part_count' => true, 'pallet_count' => true, 'box_quantity' => true, 'pcs_quantity' => true,
        'shipped_boxes' => true, 'shipped_pcs' => true, 'identity_cycle' => true];

    private array $columns;
    private array $keys;

    public function __construct(private array $filters, private string $kind, private ?string $shipment)
    {
        $common = ['scope' => 'Lingkup', 'event_key' => 'ID pengiriman', 'reference' => 'Delivery / batch', 'customer_name' => 'Customer',
            'occurred_at' => 'Selesai dikirim', 'status' => 'Status'];
        $this->columns = $common + match ($kind) {
            'summary' => ['order_id' => 'ID order/rencana', 'session_id' => 'Sesi / planning', 'delivery_deadline' => 'Tenggat delivery',
                'part_count' => 'Jumlah part', 'pallet_count' => 'Jumlah pallet', 'box_quantity' => 'Jumlah box', 'pcs_quantity' => 'Jumlah PCS',
                'shipped_boxes' => 'Box kirim netto', 'shipped_pcs' => 'PCS kirim netto', 'operator_name' => 'Operator tercatat',
                'started_at' => 'Mulai proses', 'changed_at' => 'Waktu Redo/perubahan', 'legacy' => 'Referensi delivery tersedia',
                'delivery_notes' => 'Catatan delivery / sumber dokumen', 'approval_notes' => 'Catatan approval', 'notes' => 'Catatan transaksi ringkas'],
            'parts' => ['part_number' => 'Nomor part label', 'document_number' => 'Nomor part dokumen', 'box_quantity' => 'Jumlah box', 'pcs_quantity' => 'Jumlah PCS'],
            default => ['box_number' => 'ID Box', 'part_number' => 'Nomor part label', 'document_number' => 'Nomor part dokumen',
                'box_quantity' => 'Jumlah box', 'pcs_quantity' => 'Jumlah PCS', 'pallet_number' => 'Pallet', 'location' => 'Lokasi tercatat',
                'operator_name' => 'Operator tercatat', 'received_at' => 'Pertama diterima', 'scanned_at' => 'Scan/verifikasi', 'scanner_name' => 'Petugas scan/verifikasi',
                'placed_at' => 'Penempatan', 'placer_name' => 'Petugas penempatan', 'changed_at' => 'Waktu Redo/perubahan',
                'notes' => 'Catatan transaksi', 'delivery_notes' => 'Catatan delivery / sumber dokumen', 'approval_notes' => 'Catatan approval',
                'identity_cycle' => 'Penggunaan ID Box'],
        };
        $this->keys = array_keys($this->columns);
    }

    public function title(): string
    {
        return ['summary' => 'Ringkasan Delivery', 'parts' => 'Rincian Part', 'boxes' => 'Rincian Box'][$this->kind];
    }

    public function query()
    {
        $service = app(ShipmentReportService::class);
        return match ($this->kind) {
            'summary' => $service->query($this->filters, $this->shipment)->orderBy('event_key'),
            'parts' => $service->parts($this->filters, $this->shipment),
            default => $service->selectedLines($this->filters, $this->shipment)->orderBy('event_key')
                ->orderBy('pallet_number')->orderBy('box_number')->orderBy('id')->orderBy('line_pallet_id')->orderBy('line_item_id'),
        };
    }

    public function generator(): Generator
    {
        // A single ordered query avoids rerunning the report's aggregates for every page.
        yield from $this->query()->cursor();
    }

    public function stream(): array
    {
        return [
            'title' => $this->title(),
            'headings' => $this->headings(),
            'rows' => $this->streamRows(),
            'widths' => array_map(fn ($key) => str_contains($key, 'notes') ? 48 : 24, $this->keys),
            'dates' => array_filter($this->keys, fn ($key) => isset(self::DATES[$key])),
            'autofilter' => true,
        ];
    }

    private function streamRows(): Generator
    {
        foreach (ReportCursor::rows($this->query()) as $row) {
            $values = $this->map($row);
            foreach ($this->keys as $index => $key) {
                if (isset(self::QUANTITIES[$key]) && is_numeric($values[$index])) {
                    $values[$index] = $values[$index] + 0;
                } elseif ($values[$index] !== null && ! isset(self::DATES[$key])) {
                    $values[$index] = (string) $values[$index];
                }
            }
            yield $values;
        }
    }

    public function headings(): array { return array_values($this->columns); }

    public function map($row): array
    {
        return array_map(function ($key) use ($row) {
            $value = $row->$key ?? null;
            return match (true) {
                $key === 'scope' => $this->filters['scope'] === 'export' ? 'Ekspor' : 'Lokal',
                $key === 'status' => ShipmentReportService::STATUSES[$value] ?? $value,
                $key === 'legacy' => $value ? 'Tidak, catatan lama' : 'Ya',
                $key === 'reference' => ShipmentReportService::reference($row),
                isset(self::DATES[$key]) && (bool) $value => Date::dateTimeToExcel(\Carbon\Carbon::parse($value)),
                default => $value,
            };
        }, $this->keys);
    }

    public function bindValue(Cell $cell, $value): bool
    {
        $key = $this->keys[Coordinate::columnIndexFromString($cell->getColumn()) - 1] ?? '';
        if ((isset(self::QUANTITIES[$key]) || isset(self::DATES[$key])) && is_numeric($value)) {
            $cell->setValueExplicit((float) $value, DataType::TYPE_NUMERIC);
        } elseif ($value === null) {
            $cell->setValueExplicit(null, DataType::TYPE_NULL);
        } else {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
        }
        return true;
    }

    public function columnFormats(): array
    {
        $formats = [];
        foreach ($this->keys as $index => $key) {
            if (isset(self::DATES[$key])) $formats[Coordinate::stringFromColumnIndex($index + 1)] = 'dd/mm/yyyy hh:mm';
        }
        return $formats;
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');
        $sheet->setAutoFilter($sheet->calculateWorksheetDimension());
        foreach ($this->keys as $index => $key) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth(str_contains($key, 'notes') ? 48 : 24);
        }
        return [1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '0C7779']]]];
    }
}
