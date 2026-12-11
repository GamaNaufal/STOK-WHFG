<?php

namespace App\Support;

use Illuminate\Validation\Rule;

class ExportWarehouseAddress
{
    private const LABELS = [
        'line_1' => 'Alamat utama',
        'line_2' => 'Detail gedung atau unit',
        'region' => 'Provinsi atau wilayah',
        'city' => 'Kota atau lokalitas',
        'district' => 'Distrik atau kecamatan',
        'postal_code' => 'Kode pos',
        'sorting_code' => 'Kode sortir pos',
    ];

    private const MAX_LENGTH = [
        'line_1' => 255, 'line_2' => 255, 'region' => 120, 'city' => 120,
        'district' => 120, 'postal_code' => 24, 'sorting_code' => 24,
    ];

    private ?array $countries = null;

    public function countries(): array
    {
        return $this->countries ??= $this->readReference('countries');
    }

    public function labels(): array
    {
        return self::LABELS;
    }

    public function printLines(?array $address): array
    {
        $country = $this->countries()[$address['country'] ?? ''] ?? null;
        if (! $country) {
            return [];
        }
        foreach ($country['fields'] as $key => $field) {
            if ($field['required'] && trim($address[$key] ?? '') === '') {
                return [];
            }
        }

        return array_values(array_filter([
            $address['line_1'] ?? '', $address['line_2'] ?? '',
            implode(', ', array_filter([$address['district'] ?? '', $address['city'] ?? ''])),
            implode(' ', array_filter([$address['region'] ?? '', $address['postal_code'] ?? '', $address['sorting_code'] ?? ''])),
            $country['name'],
        ], fn ($line) => trim($line) !== ''));
    }

    public function rules(mixed $country): array
    {
        $fields = is_string($country) ? ($this->countries()[$country]['fields'] ?? []) : [];
        $rules = [
            'warehouse_address' => ['required', 'array:country,'.implode(',', array_keys(self::LABELS))],
            'warehouse_address.country' => ['required', 'string', Rule::in(array_keys($this->countries()))],
        ];
        foreach (self::MAX_LENGTH as $key => $length) {
            $rules['warehouse_address.'.$key] = isset($fields[$key])
                ? [$fields[$key]['required'] ? 'required' : 'nullable', 'string', 'max:'.$length]
                : ['exclude'];
        }

        return $rules;
    }

    public function attributes(mixed $country): array
    {
        $fields = is_string($country) ? ($this->countries()[$country]['fields'] ?? []) : [];
        $attributes = ['warehouse_address' => 'alamat gudang', 'warehouse_address.country' => 'negara'];
        foreach (self::LABELS as $key => $label) {
            $attributes['warehouse_address.'.$key] = mb_strtolower($fields[$key]['label'] ?? $label);
        }

        return $attributes;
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
