<?php

namespace App\Exports\Sheets;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockOpnameSheet
{
    public function __construct(
        private readonly string $title,
        private readonly array $headings,
        public readonly iterable $rows,
        private readonly array $widths = [],
        private readonly array $dateRanges = [],
    ) {}

    public function stream(): array
    {
        $widths = $dates = $dateCells = [];
        foreach ($this->headings as $index => $heading) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $widths[] = $this->widths[$column] ?? max(15, mb_strlen($heading) + 4);
            if (in_array($column, $this->dateRanges, true)) {
                $dates[$index] = true;
            }
        }
        foreach ($this->dateRanges as $range) {
            if (str_contains($range, ':')) {
                $dateCells += array_fill_keys(Coordinate::extractAllCellReferencesInRange($range), true);
            }
        }

        return ['title' => $this->title, 'headings' => $this->headings, 'rows' => $this->rows, 'widths' => $widths,
            'dates' => $dates, 'date_cells' => $dateCells, 'seconds' => true, 'autofilter' => count($this->headings) > 2];
    }

    public function layout(Worksheet $sheet): array
    {
        $sheet->setTitle($this->title);
        $sheet->fromArray($this->headings, null, 'A1', true);

        $columns = [];
        foreach ($this->headings as $index => $heading) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->getColumnDimension($column)->setWidth($this->widths[$column] ?? max(15, mb_strlen($heading) + 4));
            $format = match (true) {
                in_array($column, $this->dateRanges, true) => 'dd/mm/yyyy hh:mm:ss',
                $heading === 'ID Box', $heading === 'Input scan / ID Box', str_starts_with($heading, 'Nomor part') => '@',
                default => null,
            };
            if ($format !== null) {
                $sheet->getStyle($column.'2')->getNumberFormat()->setFormatCode($format);
            }
            $columns[$index] = ['name' => $column, 'style' => $sheet->getCell($column.'2')->getXfIndex()];
        }
        $cellStyles = [];
        foreach ($this->dateRanges as $range) {
            if (str_contains($range, ':')) {
                $sheet->getStyle($range)->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm:ss');
                foreach (Coordinate::extractAllCellReferencesInRange($range) as $cell) {
                    $cellStyles[$cell] = $sheet->getCell($cell)->getXfIndex();
                }
            }
        }

        $sheet->freezePane('A2');
        $sheet->getRowDimension(1)->setRowHeight(32);
        $headerRange = 'A1:'.$columns[array_key_last($columns)]['name'].'1';
        if (count($columns) > 2) {
            $sheet->setAutoFilter($headerRange);
        }
        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '0C7779']],
        ]);

        return ['columns' => $columns, 'cellStyles' => $cellStyles];
    }
}
