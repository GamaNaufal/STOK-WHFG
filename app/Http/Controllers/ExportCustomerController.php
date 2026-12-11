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
        return view('export.customers.index', compact('customers', 'q', 'ready', 'archived') + ['countries' => $this->addresses->countries()]);
    }

    public function create()
    {
        abort_unless(app(ExportCustomerStockPolicy::class)->ready(), 503);

        return $this->form(null);
    }

    public function edit(ExportCustomer $customer) { return $this->form($customer); }

    private function form(?ExportCustomer $customer)
    {
        return view('export.customers.form', [
            'customer' => $customer, 'countries' => $this->addresses->countries(), 'addressLabels' => $this->addresses->labels(),
        ]);
    }

    private function data(Request $request, bool $edit): array
    {
        $country = $request->input('warehouse_address.country');

        return $request->validate(['code' => 'required|string|max:100', 'name' => 'required|string|max:255',
            'aliases' => 'nullable|string|max:20000', 'revision' => ($edit ? 'required' : 'nullable').'|integer|min:1']
            + $this->addresses->rules($country), [
                'warehouse_address.required' => 'Isi alamat gudang customer.',
                'warehouse_address.country.required' => 'Pilih negara tujuan.',
                'warehouse_address.country.in' => 'Pilih negara yang tersedia di daftar.',
                'warehouse_address.*.required' => 'Kolom :attribute wajib diisi.',
                'warehouse_address.*.string' => 'Kolom :attribute harus berupa teks.',
                'warehouse_address.*.max' => 'Kolom :attribute maksimal :max karakter.',
            ], $this->addresses->attributes($country)) + ['is_active' => true];
    }
    public function store(Request $request, ExportCustomerService $service)
    {
        $service->save($this->data($request, false), $request->user());
        return redirect()->route('export.customers.index')->with('success', 'Customer ditambahkan.');
    }
    public function update(Request $request, ExportCustomer $customer, ExportCustomerService $service)
    {
        $service->save($this->data($request, true), $request->user(), $customer->id);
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
