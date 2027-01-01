<?php

namespace App\Services;

use App\Models\{ExportCustomer, ExportMasterLocation, MasterLocation, PartSetting};
use Illuminate\Support\Collection;

/** Form options only. Business validation always reads the current records. */
final class DisplayCatalog
{
    public function __construct(private ReadCache $cache) {}

    public function capacities(): Collection
    {
        return collect($this->cache->remember('parts', 'capacities', fn () =>
            PartSetting::orderBy('part_number')->pluck('qty_box', 'part_number')->all()));
    }

    public function numbers(): Collection
    {
        return $this->capacities()->keys()->map(fn ($number) => (string) $number);
    }

    public function deliveryParts(): array
    {
        return $this->cache->remember('parts', 'documents', fn () =>
            PartSetting::with('documentNumbers')->orderBy('part_number')
                ->get(['id', 'part_number', 'qty_box'])->toArray(), lock: true);
    }

    public function customers(bool $aliases = false): Collection
    {
        if (! app(ExportCustomerStockPolicy::class)->ready()) return collect();

        // A form for an old plan may append an inactive customer. Keep that local.
        return clone $this->cache->remember('customers', $aliases ? 'aliases' : 'active', fn () =>
            ExportCustomer::where('is_active', true)->orderBy('name')
                ->when($aliases, fn ($query) => $query->with('aliases'))
                ->get(['id', 'name', 'code', 'is_active']));
    }

    public function locationLabels(bool $export): Collection
    {
        return $this->cache->remember('locations', $export ? 'export' : 'domestic', fn () =>
            ($export ? ExportMasterLocation::query() : MasterLocation::query())->orderBy('code')->get(['id', 'code']));
    }
}
