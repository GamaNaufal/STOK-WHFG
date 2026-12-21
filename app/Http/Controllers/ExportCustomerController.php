<?php

namespace App\Http\Controllers;

use App\Models\ExportCustomer;
use App\Services\{ExportCustomerService, ExportCustomerStockPolicy};
use App\Support\ExportWarehouseAddress;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExportCustomerController extends Controller
{
    public function __construct(private readonly ExportWarehouseAddress $addresses) {}

    public function index(Request $request)
    {
        $ready = app(ExportCustomerStockPolicy::class)->ready();
        $filters = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:archived']);
        $q = trim($filters['q'] ?? '');
        $archived = ($filters['status'] ?? null) === 'archived';
        $customers = $ready ? ExportCustomer::with('aliases')->when($archived, fn ($query) => $query->onlyTrashed())->when($q !== '', fn ($query) => $query->where(fn ($r) =>
            $r->where('name', 'like', '%'.$q.'%')->orWhere('code', 'like', '%'.$q.'%')->orWhereHas('aliases', fn ($a) => $a->where('label', 'like', '%'.$q.'%'))))
            ->orderBy('name')->paginate(20)->withQueryString() : null;
        return view('export.customers.index', compact('customers', 'q', 'ready', 'archived') + ['addresses' => $this->addresses]);
    }

    public function create()
    {
        abort_unless(app(ExportCustomerStockPolicy::class)->ready(), 503);

        return $this->form(null);
    }

    public function edit(ExportCustomer $customer) { return $this->form($customer); }

    private function form(?ExportCustomer $customer)
    {
        $storedAddress = $customer?->warehouse_address;

        return view('export.customers.form', [
            'customer' => $customer,
            'address' => $this->addresses->formValues($storedAddress),
            'legacyAddress' => $storedAddress && ! isset($storedAddress['text']),
        ]);
    }

    private function data(Request $request, ?ExportCustomer $customer = null): array
    {
        $address = $request->input('warehouse_address');
        $storedAddress = $customer?->warehouse_address;
        $keepLegacy = false;
        if (is_array($address) && is_string($address['text'] ?? null)) {
            $address['text'] = str_replace(["\r\n", "\r"], "\n", $address['text']);
            $request->merge(['warehouse_address' => $address]);

            if ($storedAddress && ! isset($storedAddress['text'])) {
                $legacy = $this->addresses->formValues($storedAddress);
                $keepLegacy = ($address['country'] ?? null) === $legacy['country'] && $address['text'] === $legacy['text'];
            }
        }

        $data = $request->validate(['code' => 'required|string|max:100', 'name' => 'required|string|max:255',
            'aliases' => 'nullable|string|max:20000', 'revision' => ($customer ? 'required' : 'nullable').'|integer|min:1']
            + $this->addresses->rules($keepLegacy), [
                'warehouse_address.required' => 'Isi alamat gudang customer.',
                'warehouse_address.country.required' => 'Isi negara tujuan.',
                'warehouse_address.text.required' => 'Isi alamat gudang customer.',
                'warehouse_address.*.string' => 'Kolom :attribute harus berupa teks.',
                'warehouse_address.*.max' => 'Kolom :attribute maksimal :max karakter.',
            ], ['warehouse_address.country' => 'negara', 'warehouse_address.text' => 'alamat gudang']);

        if ($keepLegacy) {
            unset($data['warehouse_address']);
        }

        return $data + ['is_active' => true];
    }
    public function store(Request $request, ExportCustomerService $service)
    {
        $service->save($this->data($request), $request->user());
        return redirect()->route('export.customers.index')->with('success', 'Customer ditambahkan.');
    }
    public function update(Request $request, ExportCustomer $customer, ExportCustomerService $service)
    {
        $service->save($this->data($request, $customer), $request->user(), $customer->id);
        return redirect()->route('export.customers.index')->with('success', 'Master customer diperbarui, snapshot delivery lama tetap.');
    }

    public function destroy(Request $request, ExportCustomer $customer, ExportCustomerService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->setArchived($customer->id, (int) $data['revision'], true, $request->user());

        return back(fallback: route('export.customers.index'))->with('success', 'Customer diarsipkan. Riwayatnya tetap tersedia.');
    }

    public function restore(Request $request, ExportCustomer $customer, ExportCustomerService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->setArchived($customer->id, (int) $data['revision'], false, $request->user());

        return back(fallback: route('export.customers.index', ['status' => 'archived']))->with('success', 'Customer diaktifkan kembali.');
    }

    public function options(Request $request, ExportCustomerService $service)
    {
        $data = $request->validate(['q' => 'nullable|string|max:255', 'code' => 'nullable|string|max:100']);
        return response()->json($service->resolve($data['q'] ?? '', $data['code'] ?? ''))->header('Cache-Control', 'private, no-store');
    }

    public function addressOptions(Request $request)
    {
        $data = $request->validate([
            'country' => ['required', 'string', Rule::in(array_keys($this->addresses->countries()))],
            'field' => 'required|in:region,city,district', 'q' => 'nullable|string|max:120',
            'region' => 'nullable|string|max:120', 'city' => 'nullable|string|max:120',
        ]);

        return response()->json($this->addresses->suggestions($data['country'], $data['field'], $data['q'] ?? '',
            $data['region'] ?? '', $data['city'] ?? ''));
    }
}
