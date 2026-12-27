<?php

namespace App\Exports;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Generator;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use RuntimeException;
use SplTempFileObject;

/** A single pass over the activities supplies all tabs. Keep only the populated optional columns. */
final class AuditSheet
{
    private SplTempFileObject $file;
    private array $used = [];
    private array $mixedDates = [];
    public int $count = 0;

    public function __construct(
        private readonly string $name,
        private readonly array $widths,
        private readonly array $dates = [],
        private readonly array $optional = [],
        private readonly array $highlights = [],
    ) {
        $this->file = new SplTempFileObject(512 * 1024);
    }

    public function add(array $row): void
    {
        foreach ($row as $index => $value) {
            if ($value instanceof DateTimeInterface) {
                // Mixed columns (before/after) must retain both numeric deltas and sortable Excel dates.
                $row[$index] = ['date' => self::date($value)];
                $this->mixedDates[$index] = $this->used[$index] = true;
            } elseif (! is_scalar($value) || $value === '') {
                $row[$index] = null;
            } else {
                $this->used[$index] = true;
            }
        }
        if (count($row) !== count($this->widths)) {
            throw new RuntimeException('Invalid column count for '.$this->name);
        }
        $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)."\n";
        if ($this->file->fwrite($line) !== strlen($line)) {
            throw new RuntimeException('Cannot stage audit worksheet.');
        }
        $this->count++;
    }

    public function sheet(): array
    {
        $columns = array_keys($this->widths);
        if ($this->count) {
            foreach ($columns as $index => $name) {
                if (! isset($this->used[$index]) && in_array($name, $this->optional, true)) {
                    unset($columns[$index]);
                }
            }
        }
        $names = array_values($columns);
        $styles = [];
        foreach ($names as $index => $name) {
            if (isset($this->highlights[$name])) {
                $styles[$index] = $this->highlights[$name];
            }
        }

        return [
            'title' => $this->name, 'headings' => $names, 'rows' => $this->rows($columns),
            'widths' => array_values(array_intersect_key($this->widths, array_flip($names))),
            'dates' => array_intersect($names, $this->dates), 'seconds' => true,
            'autofilter' => true, 'highlights' => $styles, 'header_height' => 30,
        ];
    }

    private function rows(array $columns): Generator
    {
        $this->file->rewind();
        for ($n = 0; $n < $this->count; $n++) {
            $row = json_decode($this->file->fgets(), true, 512, JSON_THROW_ON_ERROR);
            foreach ($this->mixedDates as $index => $_) {
                if (is_array($row[$index])) {
                    $row[$index] = Date::excelToDateTimeObject($row[$index]['date']);
                }
            }
            yield array_intersect_key($row, $columns);
        }
    }

    public static function date(mixed $value): ?float
    {
        if ($value instanceof DateTimeInterface) {
            return Date::dateTimeToExcel($value);
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d\d-\d\d(?:[ T]|$)/', $value)) {
            return null;
        }
        try {
            return Date::dateTimeToExcel(CarbonImmutable::parse($value)->setTimezone(config('app.timezone')));
        } catch (\Throwable) {
            return null;
        }
    }
}
