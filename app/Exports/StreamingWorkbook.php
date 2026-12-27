<?php

namespace App\Exports;

use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use XMLWriter;
use ZipArchive;

/** Writes tabular XLSX reports using inline text cells and disk-backed worksheet XML. */
final class StreamingWorkbook
{
    public const DATA_ROWS_PER_SHEET = 1048575;
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public function download(iterable $sheets, string $name): BinaryFileResponse
    {
        $directory = storage_path('app/private/report-downloads');
        File::ensureDirectoryExists($directory, 0700);
        $path = $this->temporary($directory, 'report-');
        try {
            $this->write($path, $sheets);
            clearstatcache(true, $path);

            return response()->download($path, $name, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ])->setPrivate()->deleteFileAfterSend();
        } catch (\Throwable $e) {
            File::delete($path);
            throw $e;
        }
    }

    /**
     * Each sheet supplies title, headings, iterable rows and optional widths,
     * zero-based date columns, and autofilter. The header counts toward the limit.
     */
    public function write(string $path, iterable $sheets, int $worksheetLimit = 1048576): void
    {
        if ($worksheetLimit < 2 || $worksheetLimit > 1048576) {
            throw new \InvalidArgumentException('Invalid worksheet row limit.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot open temporary XLSX.');
        }
        $files = $titles = [];
        try {
            foreach ($sheets as $sheet) {
                $segment = 1;
                $xml = $this->startSheet($sheet, dirname($path), $files);
                $titles[] = $sheet['title'];
                $rowNumber = 1;
                foreach ($sheet['rows'] as $row) {
                    if ($rowNumber === $worksheetLimit) {
                        $this->finishSheet($xml, $sheet, $rowNumber);
                        $xml = $this->startSheet($sheet, dirname($path), $files);
                        $suffix = ' '.(++$segment);
                        $titles[] = mb_substr($sheet['title'], 0, 31 - strlen($suffix)).$suffix;
                        $rowNumber = 1;
                    }
                    $this->row($xml, array_values($row), ++$rowNumber, $sheet['dates'] ?? [],
                        $sheet['date_cells'] ?? [], ($sheet['seconds'] ?? false) ? '3' : '2', $sheet['highlights'] ?? []);
                }
                $this->finishSheet($xml, $sheet, $rowNumber);
                unset($xml);
            }

            foreach ($files as $index => $file) {
                if (! $zip->addFile($file, 'xl/worksheets/sheet'.($index + 1).'.xml')) {
                    throw new RuntimeException('Cannot add worksheet to XLSX.');
                }
            }
            foreach ($this->package($titles) as $name => $xml) {
                if (! $zip->addFromString($name, $xml)) {
                    throw new RuntimeException('Cannot add workbook metadata.');
                }
            }
            if (! $zip->close()) {
                throw new RuntimeException('Cannot finalize XLSX.');
            }
        } catch (\Throwable $e) {
            unset($xml, $zip);
            File::delete($path);
            throw $e;
        } finally {
            File::delete($files);
        }
    }

    private function temporary(string $directory, string $prefix): string
    {
        $directory = realpath($directory) ?: $directory;
        $path = tempnam($directory, $prefix);
        if ($path === false || dirname($path) !== $directory) {
            if ($path !== false) {
                File::delete($path);
            }
            throw new RuntimeException('Cannot create a private temporary workbook file.');
        }

        return $path;
    }

    private function startSheet(array $sheet, string $directory, array &$files): XMLWriter
    {
        $files[] = $file = $this->temporary($directory, 'sheet-');
        $xml = new XMLWriter;
        if (! $xml->openUri($file)) {
            throw new RuntimeException('Cannot open worksheet XML.');
        }
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'worksheet', self::MAIN);
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>');
        if (! empty($sheet['widths'])) {
            $xml->startElement('cols');
            foreach (array_values($sheet['widths']) as $index => $width) {
                $number = $index + 1;
                $xml->writeRaw("<col min=\"{$number}\" max=\"{$number}\" width=\"{$width}\" customWidth=\"1\"/>");
            }
            $xml->endElement();
        }
        $xml->startElement('sheetData');
        $this->row($xml, $sheet['headings'], 1, [], height: $sheet['header_height'] ?? null);

        return $xml;
    }

    private function row(XMLWriter $xml, array $values, int $number, array $dates, array $dateCells = [], string $dateStyle = '2', array $highlights = [], ?int $height = null): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);
        if ($height !== null) {
            $xml->writeAttribute('ht', (string) $height);
            $xml->writeAttribute('customHeight', '1');
        }
        foreach ($values as $index => $value) {
            if ($value === null) {
                continue;
            }
            $date = $value instanceof \DateTimeInterface;
            if ($date) {
                $value = Date::dateTimeToExcel($value);
            }
            $numeric = is_int($value) || is_float($value);
            $xml->startElement('c');
            $address = Coordinate::stringFromColumnIndex($index + 1).$number;
            $xml->writeAttribute('r', $address);
            $style = $numeric && ($date || isset($dates[$index]) || isset($dateCells[$address])) ? $dateStyle : '0';
            if (! $numeric && isset($highlights[$index][$value])) {
                $style = match ($highlights[$index][$value]) {
                    'positive' => '4', 'attention' => '5', 'neutral' => '6', default => $style,
                };
            }
            $xml->writeAttribute('s', $number === 1 ? '1' : $style);
            if ($numeric) {
                $xml->writeElement('v', json_encode($value, JSON_THROW_ON_ERROR));
            } else {
                XlsxTextCell::writeInline($xml, (string) $value);
            }
            $xml->endElement();
        }
        $xml->endElement();
    }

    private function finishSheet(XMLWriter $xml, array $sheet, int $rows): void
    {
        $xml->endElement();
        if ($sheet['autofilter'] ?? false) {
            $lastColumn = Coordinate::stringFromColumnIndex(count($sheet['headings']));
            $xml->writeRaw("<autoFilter ref=\"A1:{$lastColumn}{$rows}\"/>");
        }
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();
    }

    private function package(array $titles): array
    {
        $rels = $sheets = $types = '';
        foreach ($titles as $index => $title) {
            $number = $index + 1;
            $title = htmlspecialchars($title, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $sheets .= "<sheet name=\"{$title}\" sheetId=\"{$number}\" r:id=\"rId{$number}\"/>";
            $rels .= '<Relationship Id="rId'.$number.'" Type="'.self::REL.'/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
            $types .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $rels .= '<Relationship Id="styles" Type="'.self::REL.'/styles" Target="styles.xml"/>';

        return [
            '[Content_Types].xml' => '<Types xmlns="'.self::PACKAGE.'/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>',
            '_rels/.rels' => '<Relationships xmlns="'.self::PACKAGE.'/relationships"><Relationship Id="workbook" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.self::PACKAGE.'/relationships">'.$rels.'</Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::REL.'"><bookViews><workbookView/></bookViews><sheets>'.$sheets.'</sheets></workbook>',
            'xl/styles.xml' => '<styleSheet xmlns="'.self::MAIN.'">'
                .'<numFmts count="2"><numFmt numFmtId="164" formatCode="dd/mm/yyyy hh:mm"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy hh:mm:ss"/></numFmts>'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="6"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FF0C7779"/><bgColor indexed="64"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFD6F2EB"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFEAC1"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFEBF0F5"/></patternFill></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="7"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
                .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
                .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
                .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
                .'<xf numFmtId="0" fontId="0" fillId="3" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
                .'<xf numFmtId="0" fontId="0" fillId="4" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
                .'<xf numFmtId="0" fontId="0" fillId="5" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs>'
                .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ];
    }
}
