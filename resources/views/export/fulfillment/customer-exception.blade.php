@extends('shared.layouts.app')
@section('title', 'Ambil Dari Stok Lain')
@section('styles')<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}"><link rel="stylesheet" href="{{ asset('css/pages/export-fulfillment.css') }}"><link rel="stylesheet" href="{{ asset('css/pages/export-customer-stock.css') }}">@endsection
@section('content')
<div class="delivery-plan-page customer-stock-page">
    @php($generalSource = \App\Services\ExportCustomerStockExceptionService::GENERAL_SOURCE)
    <header class="plan-header">
        <div>
            <a class="plan-back" href="{{ route('export.fulfillment.show', $delivery) }}">Kembali Ke Delivery Schedule</a>
            <span class="plan-eyebrow">{{ $delivery->plan_code }}</span>
            <h1>Ambil Dari Stok Lain</h1>
            <p>{{ $delivery->customer_name }} · Pallet {{ $item->pallet->position }} · {{ $item->part_number }} · {{ $item->pcs_per_box }} PCS/box</p>
        </div>
    </header>
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <section class="plan-panel"><div class="plan-panel-heading"><h2>Kebutuhan Dan Ketersediaan</h2></div><div class="plan-panel-body"><div class="fulfillment-numbers"><div><span>Kebutuhan pallet</span><strong>{{ $item->box_quantity }} <small>box</small></strong></div><div><span>Belum direservasi</span><strong>{{ $remaining }} <small>box</small></strong></div><div><span>Stok untuk alokasi otomatis</span><strong>{{ $normal->count() }} <small>box</small></strong></div><div><span>Kekurangan terkini</span><strong>{{ $shortage }} <small>box</small></strong></div></div><p class="plan-help">Alokasi otomatis mengikuti pilihan sumber di Rencana Delivery. Untuk menutup kekurangan, pilih box tertua dari satu sumber stok.</p></div></section>
    @if($shortage > 0)
    <section class="plan-panel">
        <div class="plan-panel-heading"><h2>Sumber Stok</h2></div>
        <div class="plan-panel-body">
            <form method="GET" action="{{ route('export.customer-exceptions.preview', $delivery) }}">
                <input type="hidden" name="item_id" value="{{ $item->id }}">
                <label for="exception-source" class="form-label">Pilih Sumber Stok</label>
                <div class="d-flex flex-wrap gap-2">
                    <select data-search-select id="exception-source" name="source_customer_id" class="form-select flex-grow-1 w-auto">
                        <option value="{{ $generalSource }}" @selected($sourceId === null)>Stok Umum</option>
                        @foreach($sources as $source)
                            <option value="{{ $source->id }}" @selected($sourceId === $source->id)>{{ $source->code }} · {{ $source->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-outline-primary">Tampilkan Stok</button>
                </div>
            </form>
            <div class="alert alert-warning mt-3 mb-0">Kepemilikan box tetap mengikuti stok sumber. Pengecualian hanya untuk {{ $delivery->plan_code }}. Jika dibatalkan, box kembali ke stok sumber setelah pengembalian fisik bila diperlukan.</div>
        </div>
        <form method="POST" action="{{ route('export.customer-exceptions.store', $delivery) }}">@csrf
            <input type="hidden" name="request_token" value="{{ old('request_token', (string)\Illuminate\Support\Str::uuid()) }}"><input type="hidden" name="item_id" value="{{ $item->id }}"><input type="hidden" name="source_customer_id" value="{{ $sourceId ?? $generalSource }}"><input type="hidden" name="delivery_revision" value="{{ $delivery->revision }}"><input type="hidden" name="plan_revision" value="{{ $plan->revision }}"><input type="hidden" name="pallet_revision" value="{{ $item->pallet->fulfillment_revision }}">
            <div class="plan-panel-heading"><h2>Box Dari {{ $sourceId === null ? 'Stok Umum' : $sources->firstWhere('id', $sourceId)->name }}</h2></div>
            <div class="plan-table-scroll"><table class="table plan-table"><thead><tr><th>Pilih</th><th>ID Box</th><th>Pemilik</th><th>Tanggal FIFO</th><th>Lokasi / Pallet</th><th>PCS</th></tr></thead><tbody>@forelse($boxes as $box)<tr><td><input type="checkbox" class="form-check-input" name="boxes[{{ $box->id }}]" value="{{ $box->revision }}" @checked($loop->index < $shortage) aria-label="Gunakan box {{ $box->box_number }}"></td><th scope="row">{{ $box->box_number }}<small class="d-block text-muted">Penggunaan {{ $box->identity_cycle }}</small></th><td>{{ $box->customer_owner_label }}</td><td>{{ $box->first_received_at->format('d/m/Y H:i') }}</td><td>{{ $box->currentPallet?->location_code }}<small class="d-block text-muted">{{ $box->currentPallet?->number }}</small></td><td>{{ $box->pcs_quantity }}</td></tr>@empty<tr><td colspan="6" class="plan-empty">Tidak ada stok sumber yang dapat dipakai. Box terikat delivery, issue, picking atau Not Full tetap dilindungi.</td></tr>@endforelse</tbody></table></div>
            <div class="plan-panel-body"><label class="form-label" for="exception-reason">Alasan Penggunaan, Wajib</label><textarea class="form-control" id="exception-reason" name="reason" rows="3" maxlength="1000" required>{{ old('reason') }}</textarea><p class="plan-help">Pilih paling banyak {{ $shortage }} box, mulai dari FIFO tertua di stok sumber. Stok diperiksa ulang saat disimpan. Sesudahnya tinjau rekomendasi FIFO sebelum picking.</p><button class="btn btn-primary" @disabled($boxes->isEmpty() || !config('export_customer_stock.writes_enabled'))>Gunakan Untuk Delivery Ini</button></div>
        </form>
    </section>
    @else<div class="alert alert-info">Stok dari sumber otomatis cukup untuk item ini. Lanjutkan alokasi atau penempatan yang tersedia.</div>@endif
    @if($active->isNotEmpty())<section class="plan-panel"><div class="plan-panel-heading"><h2>Pengecualian aktif untuk item ini</h2></div><div class="plan-panel-body">@foreach($active as $exception)<div class="d-flex flex-wrap justify-content-between gap-3 py-3 border-bottom"><div><strong>{{ $exception->snapshot['box_number'] }} · {{ $exception->snapshot['owner_customer_name'] }}</strong><p class="plan-help mb-0">{{ $exception->reason }}</p></div><form method="POST" action="{{ route('export.customer-exceptions.cancel', [$delivery, $exception->id]) }}">@csrf<input type="hidden" name="request_token" value="{{ (string)\Illuminate\Support\Str::uuid() }}"><input type="hidden" name="revision" value="{{ $exception->revision }}"><button class="btn btn-outline-danger">Batalkan pengecualian</button></form></div>@endforeach<p class="plan-help">Jika picking/penempatan sudah berjalan, gunakan Revisi pallet dan alur pengembalian fisik.</p></div></section>@endif
</div>
@endsection
