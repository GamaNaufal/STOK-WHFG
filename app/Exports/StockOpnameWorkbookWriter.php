<?php

namespace App\Exports;

use DOMDocument;
use Maatwebsite\Excel\Files\{LocalTemporaryFile, TemporaryFileFactory};
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;
use XMLWriter;
use ZipArchive;

class StockOpnameWorkbookWriter
{
    public function __construct(private readonly TemporaryFileFactory $files) {}

    public function write(StockOpnameExport $export): LocalTemporaryFile
    {
        $file = $this->files->makeLocal(fileExtension: 'xlsx');
        $sheets = [];
        $worksheetFiles = [];
        $archive = new ZipArchive;

        try {
            $workbook = new Spreadsheet;
            try {
                // Keep only the headings and style definitions in PhpSpreadsheet.
                $workbook->getDefaultStyle()->getAlignment()->setWrapText(true)->setVertical('top');
                foreach ($export->sheets() as $index => $sheet) {
                    $worksheet = $index === 0 ? $workbook->getActiveSheet() : $workbook->createSheet();
                    $sheets[$index] = ['layout' => $sheet->layout($worksheet), 'rows' => $sheet->rows];
                }
                $layoutWriter = new Xlsx($workbook);
                $layoutWriter->save($file->getLocalPath());
            } finally {
                $workbook->disconnectWorksheets();
            }

            if ($archive->open($file->getLocalPath()) !== true) {
                throw new RuntimeException('Could not open the stock opname workbook.');
            }
            $strings = $this->headingStrings($archive->getFromName('xl/sharedStrings.xml'));
            foreach ($sheets as $index => $sheet) {
                $entry = 'xl/worksheets/sheet'.($index + 1).'.xml';
                $worksheetFile = $this->files->makeLocal(fileExtension: 'xml');
                $worksheetFiles[] = $worksheetFile;
                $this->writeWorksheet($archive->getFromName($entry), $sheet['rows'], $sheet['layout'], $strings, $worksheetFile);
                if (! $archive->addFile($worksheetFile->getLocalPath(), $entry, flags: ZipArchive::FL_OVERWRITE)) {
                    throw new RuntimeException('Could not add a worksheet to the stock opname workbook.');
                }
            }
            $text = array_map(fn ($key) => substr($key, 1), array_keys($strings));
            if (! $archive->addFromString('xl/sharedStrings.xml', $layoutWriter->getWriterPartStringTable()->writeStringTable($text))) {
                throw new RuntimeException('Could not add the stock opname workbook strings.');
            }
            if (! $archive->close()) {
                throw new RuntimeException('Could not save the stock opname workbook.');
            }
            clearstatcache(true, $file->getLocalPath());

            return $file;
        } catch (Throwable $error) {
            unset($archive);
            $file->delete();
            throw $error;
        } finally {
            foreach ($worksheetFiles as $worksheetFile) {
                $worksheetFile->delete();
            }
        }
    }

    private function headingStrings(string $template): array
    {
        $document = new DOMDocument;
        $document->loadXML($template);
        $strings = [];
        foreach ($document->getElementsByTagName('si') as $index => $entry) {
            $strings[':'.$entry->textContent] = $index;
        }

        return $strings;
    }

    private function writeWorksheet(string $template, iterable $rows, array $layout, array &$strings, LocalTemporaryFile $file): void
    {
        $document = new DOMDocument;
        $document->loadXML($template);
        $sheetData = $document->getElementsByTagName('sheetData')->item(0);
        $header = $sheetData->getElementsByTagName('row')->item(0);
        // Discard cells used as style samples by the layout and keep the heading row.
        while ($header->nextSibling) {
            $sheetData->removeChild($header->nextSibling);
        }
        $sheetData->appendChild($document->createComment('rows'));

        // Buffer only a small amount of XML in PHP memory before spilling to disk.
        $data = fopen('php://temp/maxmemory:524288', 'w+b');
        try {
            $number = 1;
            $xml = new XMLWriter;
            $xml->openMemory();
            foreach ($rows as $row) {
                $number++;
                $xml->startElement('row');
                $xml->writeAttribute('r', (string) $number);
                foreach ($row as $index => $value) {
                    if ($value === null) {
                        continue;
                    }
                    $column = $layout['columns'][$index];
                    $address = $column['name'].$number;
                    $this->writeCell($xml, $address, $layout['cellStyles'][$address] ?? $column['style'], $value, $strings);
                }
                $xml->endElement();
                $this->writeBytes($data, $xml->flush());
            }

            $lastColumn = $layout['columns'][array_key_last($layout['columns'])]['name'];
            $range = 'A1:'.$lastColumn.$number;
            $document->getElementsByTagName('dimension')->item(0)->setAttribute('ref', $range);
            $document->getElementsByTagName('autoFilter')->item(0)?->setAttribute('ref', $range);
            [$before, $after] = explode('<!--rows-->', $document->saveXML(), 2);
            $output = fopen($file->getLocalPath(), 'wb');
            try {
                $this->writeBytes($output, $before);
                $length = ftell($data);
                rewind($data);
                if (stream_copy_to_stream($data, $output) !== $length) {
                    throw new RuntimeException('Could not write all stock opname rows.');
                }
                $this->writeBytes($output, $after);
            } finally {
                fclose($output);
            }
        } finally {
            fclose($data);
        }
    }

    private function writeCell(XMLWriter $xml, string $address, int $style, string|int|float|bool $value, array &$strings): void
    {
        $xml->startElement('c');
        $xml->writeAttribute('r', $address);
        if ($style !== 0) {
            $xml->writeAttribute('s', (string) $style);
        }
        if (is_string($value)) {
            // A shared string preserves leading zeros and never turns a scan into a formula.
            $key = ':'.DataType::checkString($value);
            // Retain a small shared dictionary. Unique barcode strings are written inline
            // once that dictionary fills, so memory does not grow with the scan count.
            if (! isset($strings[$key]) && count($strings) >= 8192) {
                XlsxTextCell::writeInline($xml, $value);
                $xml->endElement();

                return;
            }
            $strings[$key] ??= count($strings);
            $value = $strings[$key];
            $xml->writeAttribute('t', 's');
        } elseif (is_bool($value)) {
            $xml->writeAttribute('t', 'b');
            $value = (int) $value;
        }
        $xml->writeElement('v', json_encode($value, JSON_THROW_ON_ERROR));
        $xml->endElement();
    }

    /** @param resource $stream */
    private function writeBytes($stream, string $data): void
    {
        if (fwrite($stream, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write the stock opname worksheet.');
        }
    }
}
