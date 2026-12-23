<form method="POST" action="{{ route('box-not-full.export.store') }}" class="row g-3">
    @csrf
    <input type="hidden" name="delivery_id" value="{{ $delivery->id }}">
    <div class="col-12"><strong>{{ $delivery->plan_code }} · {{ $delivery->customer_name }}</strong></div>
    <div class="col-md-6">
        <label for="nf-pallet" class="form-label">Pallet tujuan</label>
        <select data-search-select id="nf-pallet" name="pallet_id" class="form-select" required>
            <option value="">Pilih pallet terkonfirmasi</option>
            @foreach($pallets as $pallet)
                <option value="{{ $pallet->id }}" @selected((string) old('pallet_id') === (string) $pallet->id)>
                    Pallet {{ $pallet->position }} · {{ $pallet->location_code }}
                </option>
            @endforeach
        </select>
    </div>
    <div class="col-md-6">
        <label for="nf-type" class="form-label">Jenis pengajuan</label>
        <select id="nf-type" name="request_type" class="form-select" aria-describedby="nf-type-help" required>
            <option value="supplement" @selected(old('request_type', 'supplement') === 'supplement')>Pelengkap</option>
            <option value="additional" @selected(old('request_type') === 'additional')>Tambahan Order</option>
        </select>
        <div class="form-text" id="nf-type-help">Pelengkap mengisi alokasi part dan PCS yang sudah ada pada pallet. Tambahan Order menambah jumlah RD dan pallet.</div>
    </div>
    @php($standards = $delivery->items->keyBy('part_setting_id'))
    <div class="col-12">
        <details>
            <summary>Alokasi awal Box Not Full pada pallet terkonfirmasi</summary>
            <ul class="mb-0 mt-2">
                @forelse($pallets->flatMap(fn ($pallet) => $pallet->items->filter(fn ($item) => isset($standards[$item->part_setting_id]) && $item->pcs_per_box < $standards[$item->part_setting_id]->pcs_per_box)->map(fn ($item) => [$pallet, $item])) as [$pallet, $item])
                    <li>Pallet {{ $pallet->position }} · {{ $item->part_number }} · {{ $item->pcs_per_box }} PCS/box · alokasi {{ $item->box_quantity }} box</li>
                @empty
                    <li>Belum ada alokasi awal Box Not Full pada pallet yang tersedia.</li>
                @endforelse
            </ul>
        </details>
    </div>
    <div class="col-md-4">
        <label for="nf-box" class="form-label">ID Box (8 angka)</label>
        <input id="nf-box" name="box_number" class="form-control" value="{{ old('box_number') }}" inputmode="numeric"
               maxlength="8" pattern="[0-9]{8}" autocomplete="off" required>
    </div>
    <div class="col-md-5">
        <label for="nf-part" class="form-label">Nomor part</label>
        <input id="nf-part" name="part_number" class="form-control" list="nf-parts" value="{{ old('part_number') }}"
               maxlength="100" autocomplete="off" required>
        <datalist id="nf-parts">
            @foreach($parts as $part)
                <option value="{{ $part->part_number }}">{{ $part->part_number }} · {{ $standards[$part->id]->pcs_per_box ?? $part->qty_box }} PCS/box</option>
            @endforeach
        </datalist>
    </div>
    <div class="col-md-3">
        <label for="nf-pcs" class="form-label">PCS aktual</label>
        <input id="nf-pcs" name="pcs_quantity" class="form-control" value="{{ old('pcs_quantity') }}"
               type="number" min="1" max="4294967295" step="1" required>
    </div>
    <div class="col-12">
        <label for="nf-notes" class="form-label">Alasan Box Not Full</label>
        <textarea id="nf-notes" name="notes" class="form-control" rows="2" minlength="3" maxlength="1000" required>{{ old('notes') }}</textarea>
    </div>
    <div class="col-12">
        <p class="form-text">Picking dan konfirmasi siap RD menunggu keputusan pengajuan.</p>
        <button class="btn btn-primary" type="submit">Ajukan untuk approval</button>
    </div>
</form>
