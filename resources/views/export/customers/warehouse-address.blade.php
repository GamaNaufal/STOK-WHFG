@php
    $country = old('warehouse_address.country', $address['country']);
    $addressText = old('warehouse_address.text', $address['text']);
    $addressText = is_string($addressText) ? $addressText : '';
    $length = mb_strlen($addressText);
    $limit = \App\Support\ExportWarehouseAddress::MAX_TEXT_LENGTH;
    $keepLongAddress = $legacyAddress && $addressText === $address['text'] && $country === $address['country'] && $length > $limit;
@endphp
<fieldset class="border-top mt-4 pt-3">
    <legend class="float-none w-auto fs-5 mb-1">Alamat Gudang</legend>
    @if($customer && !$customer->warehouse_address)
        <p class="text-warning-emphasis mb-2">Alamat belum lengkap. Isi alamat gudang sebelum menyimpan.</p>
    @endif
    <div class="row g-3">
        <div class="col-12 col-md-6">
            <label for="warehouse-address-country" class="form-label">Negara</label>
            <input id="warehouse-address-country" name="warehouse_address[country]" type="text"
                class="form-control @error('warehouse_address.country') is-invalid @enderror"
                value="{{ is_string($country) ? $country : '' }}" maxlength="{{ \App\Support\ExportWarehouseAddress::MAX_COUNTRY_LENGTH }}"
                @error('warehouse_address.country') aria-invalid="true" aria-describedby="warehouse-country-error" @enderror
                autocomplete="section-gudang shipping country-name" required>
            @error('warehouse_address.country')<div class="invalid-feedback" id="warehouse-country-error">{{ $message }}</div>@enderror
        </div>
        <div class="col-12">
            <label for="warehouse-address-text" class="form-label">Alamat Gudang</label>
            <textarea id="warehouse-address-text" name="warehouse_address[text]" rows="3"
                class="form-control @error('warehouse_address.text') is-invalid @enderror"
                autocomplete="section-gudang shipping street-address"
                aria-describedby="warehouse-address-help warehouse-address-count{{ $errors->has('warehouse_address.text') ? ' warehouse-address-error' : '' }}{{ $keepLongAddress ? ' warehouse-address-legacy-note' : '' }}"
                @error('warehouse_address.text') aria-invalid="true" @enderror
                data-address-limit="{{ $limit }}"
                required>{{ $addressText }}</textarea>
            @error('warehouse_address.text')<div class="invalid-feedback" id="warehouse-address-error">{{ $message }}</div>@enderror
            <p class="plan-help mb-1" id="warehouse-address-help">Isi jalan, gedung, kota, wilayah, dan kode pos sesuai alamat dari customer. Negara dicetak di baris tersendiri.</p>
            <p class="plan-help mb-0" id="warehouse-address-count">{{ $length }} / {{ $limit }} karakter</p>
            @if($keepLongAddress)
                <p class="plan-help mb-0" id="warehouse-address-legacy-note">Alamat lama tetap tersimpan. Jika alamat diubah, ringkas menjadi maksimal {{ $limit }} karakter.</p>
            @endif
        </div>
    </div>
</fieldset>
