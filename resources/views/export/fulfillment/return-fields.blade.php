@if($returns->isNotEmpty())
    <label class="form-label" for="return-destination">Tujuan pengembalian stok cadangan</label>
    <select data-search-select id="return-destination" name="destination" class="form-select" required>
        <option value="">Pilih pallet existing atau lokasi kosong</option>
        <optgroup label="Lokasi kosong">
            @foreach($locations as $location)
                <option value="location:{{ $location->id }}">{{ $location->code }} · pallet cadangan baru</option>
            @endforeach
        </optgroup>
        <optgroup label="Pallet existing">
            @foreach($pallets as $physical)
                @php
                    $limit = $physical->spareBoxLimit();
                    $incoming = $limit === null ? 0 : $returns->reject(fn ($row) => !$row->placed_at && (int) $row->stockBox->current_pallet_id === $physical->id)->count();
                    $unavailable = $limit !== null && $incoming > 0 && $physical->boxes_count + $incoming > $limit;
                @endphp
                <option value="pallet:{{ $physical->id }}" @disabled($unavailable)>{{ $physical->display_name }} · {{ $physical->location_code }} · {{ $physical->capacityLabel($physical->boxes_count) }}{{ $unavailable ? ' · Kapasitas kurang' : '' }}</option>
            @endforeach
        </optgroup>
    </select>
    <div class="form-check my-3"><input class="form-check-input" type="checkbox" name="return_confirmed" value="1" id="return-confirmed" required><label class="form-check-label" for="return-confirmed">Seluruh box bertanda wajib pengembalian fisik sudah saya letakkan di tujuan yang dipilih.</label></div>
@else<div class="alert alert-info">Tidak ada pengembalian fisik. Reservasi yang dilepas tetap pada posisi tercatat dan box yang belum ditempatkan tetap berada di antrean penerimaan.</div>@endif
