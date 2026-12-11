@php($selectedCountry = old('warehouse_address.country', $customer?->warehouse_address['country'] ?? ''))
@php($selectedFields = is_string($selectedCountry) ? ($countries[$selectedCountry]['fields'] ?? []) : [])
<fieldset class="border-top mt-4 pt-3" data-warehouse-address data-options-url="{{ route('export.customers.address-options') }}">
    <legend class="float-none w-auto fs-5 mb-1">Alamat Gudang</legend>
    @if($customer && !$customer->warehouse_address)
        <p class="text-warning-emphasis mb-2">Alamat belum lengkap. Isi alamat gudang sebelum menyimpan.</p>
    @endif
    <p class="plan-help mb-3" id="warehouse-address-help">Pilih negara tujuan. Wilayah dapat dipilih dari saran atau diketik sesuai alamat dari customer.</p>
    <div class="row g-3">
        <div class="col-12 col-md-6">
            <label for="warehouse-address-country" class="form-label">Negara <span class="text-danger" aria-hidden="true">*</span></label>
            <select id="warehouse-address-country" class="form-select" name="warehouse_address[country]" autocomplete="section-gudang shipping country" aria-describedby="warehouse-address-help" required>
                <option value="">Pilih negara</option>
                @foreach($countries as $code => $country)
                    <option value="{{ $code }}" @selected($selectedCountry === $code)>{{ $country['name'] }} ({{ $code }})</option>
                @endforeach
            </select>
        </div>
        @php($autocomplete = ['line_1' => 'address-line1', 'line_2' => 'address-line2', 'region' => 'address-level1', 'city' => 'address-level2', 'district' => 'address-level3', 'postal_code' => 'postal-code'])
        @foreach($addressLabels as $field => $label)
            @php($value = old('warehouse_address.'.$field, $customer?->warehouse_address[$field] ?? ''))
            @php($suggest = in_array($field, ['region', 'city', 'district'], true))
            <div class="{{ in_array($field, ['line_1', 'line_2'], true) ? 'col-12' : 'col-12 col-sm-6' }}" data-address-field="{{ $field }}">
                <label for="warehouse-address-{{ $field }}" class="form-label">
                    <span data-field-label>{{ $selectedFields[$field]['label'] ?? $label }}</span>
                    <span data-required-marker class="text-danger" aria-hidden="true" @if(!($selectedFields[$field]['required'] ?? $field === 'line_1')) hidden @endif>*</span>
                </label>
                <input id="warehouse-address-{{ $field }}" class="form-control" name="warehouse_address[{{ $field }}]" type="text"
                    value="{{ is_string($value) ? $value : '' }}" maxlength="{{ in_array($field, ['line_1', 'line_2'], true) ? 255 : (in_array($field, ['postal_code', 'sorting_code'], true) ? 24 : 120) }}"
                    autocomplete="{{ isset($autocomplete[$field]) ? 'section-gudang shipping '.$autocomplete[$field] : 'off' }}"
                    @if($suggest) list="warehouse-options-{{ $field }}" @endif @required($selectedFields[$field]['required'] ?? $field === 'line_1')>
                @if($suggest)<datalist id="warehouse-options-{{ $field }}"></datalist>@endif
            </div>
        @endforeach
    </div>
    <script type="application/json" data-address-rules>@json(array_column($countries, 'fields', 'code'))</script>
</fieldset>
