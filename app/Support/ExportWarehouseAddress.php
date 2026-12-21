<?php

namespace App\Support;

use Illuminate\Support\Str;

class ExportWarehouseAddress
{
    public const MAX_TEXT_LENGTH = 200;

    public const MAX_COUNTRY_LENGTH = 100;

    private ?array $countries = null;

    public function countries(): array
    {
        return $this->countries ??= $this->readReference('countries');
    }

    public function formValues(?array $address): array
    {
        $country = $address['country'] ?? '';
        if (isset($address['text'])) {
            return ['country' => $country, 'text' => $address['text']];
        }

        return [
            'country' => $country === '' ? '' : ($this->countries()[$country]['name'] ?? $country),
            'text' => Str::trim(str_replace(["\r\n", "\r"], "\n", implode("\n", $this->legacyLines($address)))),
        ];
    }

    public function printLines(?array $address): array
    {
        if (isset($address['text'])) {
            $text = Str::squish($address['text']);
            $country = Str::squish($address['country'] ?? '');

            return $text !== '' && $country !== '' ? [$text, $country] : [];
        }

        $country = $this->countries()[$address['country'] ?? ''] ?? null;
        if (! $country) {
            return [];
        }
        foreach ($country['fields'] as $key => $field) {
            if ($field['required'] && trim($address[$key] ?? '') === '') {
                return [];
            }
        }

        return [...$this->legacyLines($address), $country['name']];
    }

    private function legacyLines(?array $address): array
    {
        return array_values(array_filter([
            $address['line_1'] ?? '', $address['line_2'] ?? '',
            implode(', ', array_filter([$address['district'] ?? '', $address['city'] ?? ''])),
            implode(' ', array_filter([$address['region'] ?? '', $address['postal_code'] ?? '', $address['sorting_code'] ?? ''])),
        ], fn ($line) => trim($line) !== ''));
    }

    public function rules(bool $keepLegacy): array
    {
        return [
            'warehouse_address' => ['required', 'array:country,text'],
            'warehouse_address.country' => ['required', 'string', 'max:'.self::MAX_COUNTRY_LENGTH],
            'warehouse_address.text' => $keepLegacy ? ['required', 'string'] : ['required', 'string', 'max:'.self::MAX_TEXT_LENGTH],
        ];
    }

    public function suggestions(string $country, string $field, string $query, string $region, string $city): array
    {
        if (! isset($this->countries()[$country]['fields'][$field])) {
            return [];
        }
        $areas = $country === 'ID' ? $this->readReference('indonesia') : ($this->readReference('places')[$country] ?? []);
        $cities = $region === '' ? array_values($areas) : [$this->branch($areas, $region)];
        $names = match ($field) {
            'region' => array_filter(array_keys($areas), fn ($name) => $name !== ''),
            'city' => array_merge(...array_map('array_keys', $cities)),
            'district' => array_merge(...array_map(fn ($places) => $this->branch($places, $city), $cities)),
        };
        $query = mb_strtolower($query);
        $prefix = $other = [];
        foreach ($names as $name) {
            $normalized = mb_strtolower($name);
            if (str_starts_with($normalized, $query)) {
                $prefix[$name] = $name;
            } elseif (str_contains($normalized, $query)) {
                $other[$name] = $name;
            }
        }

        return array_slice(array_values($prefix + $other), 0, 15);
    }

    private function branch(array $regions, string $label): array
    {
        if (isset($regions[$label])) {
            return $regions[$label];
        }
        $label = mb_strtolower($label);
        foreach ($regions as $name => $children) {
            if (mb_strtolower($name) === $label) {
                return $children;
            }
        }

        return [];
    }

    private function readReference(string $file): array
    {
        return json_decode(file_get_contents(resource_path('data/export-address/'.$file.'.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
