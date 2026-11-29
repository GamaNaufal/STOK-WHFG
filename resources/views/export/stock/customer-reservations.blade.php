@extends('shared.layouts.app')
@section('title', 'Reservasi Customer Ekspor')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-customer-stock.css') }}?v={{ filemtime(public_path('css/pages/export-customer-stock.css')) }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-stock-view-switch.css') }}?v={{ filemtime(public_path('css/pages/export-stock-view-switch.css')) }}">
<script src="{{ asset('js/pages/export-stock-view-switch.js') }}?v={{ filemtime(public_path('js/pages/export-stock-view-switch.js')) }}"></script>
@endsection
@section('content')
<div class="delivery-plan-page customer-stock-page">
    @include('export.stock.header', ['stockView' => 'reservations'])
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if($legacyAllocationCount)
        <div class="alert alert-warning">
            <h2 class="h5">Alokasi Lama Perlu Ditinjau</h2>
            <p>{{ $legacyAllocationCount }} box Umum masih terikat ke delivery customer master. Box ditahan sampai ada keputusan.</p>
            <a class="btn btn-outline-dark" href="{{ route('export.stock.legacy-review') }}">Tinjau Alokasi Lama</a>
        </div>
    @endif
    <p class="alert alert-info">Pilih box cadangan, lalu pilih customer baru atau Umum melalui Ubah Pemilik Stok.</p>
    <section class="plan-panel"><form method="GET" class="plan-panel-body"><input type="hidden" name="customer_view" value="reservations"><div class="row g-3 align-items-end"><div class="col-md-4"><label for="reservation-search" class="form-label">Cari box, part atau pallet</label><input class="form-control" id="reservation-search" name="q" maxlength="100" value="{{ $q }}"></div><div class="col-md-3"><label for="reservation-owner" class="form-label">Pemilik stok</label><select id="reservation-owner" name="owner" class="form-select"><option value="">Semua pemilik</option><option value="general" @selected($owner==='general')>Umum</option>@foreach($ownerCustomers as $customer)<option value="{{ $customer->id }}" @selected((string)$owner===(string)$customer->id)>{{ $customer->name }}{{ $customer->is_active ? '' : ', nonaktif' }}</option>@endforeach</select></div><div class="col-md-3"><label for="reservation-process" class="form-label">Status proses</label><select class="form-select" id="reservation-process" name="process"><option value="">Semua status</option><option value="free" @selected($process==='free')>Dapat dikelola</option><option value="locked" @selected($process==='locked')>Terikat / terkunci</option></select></div><div class="col-md-2"><button class="btn btn-outline-primary w-100">Tampilkan</button></div></div></form>
    <form method="POST" action="{{ route('export.stock.customer-reservations') }}" data-customer-reservations>@csrf<input type="hidden" name="request_token" value="{{ old('request_token', (string)\Illuminate\Support\Str::uuid()) }}">
        @php($canManage = auth()->user()->canAccess('export_stock_customer_manage') && config('export_customer_stock.writes_enabled'))
        <div class="customer-stock-selection"><strong><span data-selected-count>0</span> box dipilih</strong>@if($canManage)<button type="button" class="btn btn-primary" data-open-reservation aria-controls="reservation-editor" aria-expanded="false" hidden>Ubah Pemilik Stok</button>@endif<span class="plan-help">Perubahan pemilik tersedia untuk box cadangan yang bebas dan sudah ditempatkan.</span></div>
        <div class="plan-table-scroll"><table class="table plan-table"><thead><tr><th><input class="form-check-input" type="checkbox" data-select-all aria-label="Pilih semua box yang dapat dikelola pada halaman ini" @disabled(!$canManage)></th><th>ID Box / Part</th><th>Pemilik customer</th><th>Posisi fisik</th><th>Status / Tujuan delivery</th></tr></thead><tbody>
        @forelse($boxes as $box)<tr><td><input class="form-check-input" type="checkbox" name="boxes[{{ $box->id }}]" value="{{ $box->revision }}" aria-label="Pilih box {{ $box->box_number }}" @disabled(!$canManage || !$box->customer_editable) @checked($canManage && $box->customer_editable && (int) old('boxes.'.$box->id) === $box->revision)></td><th scope="row">{{ $box->box_number }}<small class="d-block text-muted">{{ $box->part_number }} · {{ number_format($box->pcs_quantity,0,',','.') }} PCS · Penggunaan {{ $box->identity_cycle }}</small>@if(auth()->user()->canAccess('export_stock_history'))<a class="btn btn-sm btn-link p-0" href="{{ route('export.stock.box-history', ['box_number' => $box->box_number]) }}">Riwayat box</a>@endif</th><td><span class="customer-owner-label">{{ $box->customer_owner_label }}</span></td><td>{{ $box->currentPallet?->location_code ?? 'Belum ditempatkan' }}<small class="d-block text-muted">{{ $box->currentPallet?->number }}</small></td><td>@if($box->fulfillment){{ $box->fulfillment->plannedItem->pallet->palletPlan->deliveryPlan->plan_code }}<small class="d-block text-muted">Tujuan {{ $box->fulfillment->plannedItem->pallet->palletPlan->deliveryPlan->customer_name }}</small>@else{{ $box->customer_editable ? 'Cadangan tersedia' : $box->expiry_label }}@endif @unless($box->customer_editable)<span class="d-block text-muted"><i class="bi bi-lock" aria-hidden="true"></i> Terkunci untuk pengubahan reservasi</span>@endunless</td></tr>
        @empty<tr><td colspan="5" class="plan-empty">Tidak ada box sesuai filter.</td></tr>@endforelse
        </tbody></table></div>
        @if($canManage)
            <fieldset class="plan-panel-body customer-reservation-editor" id="reservation-editor">
                <h2 class="fs-6 mb-3">Ubah Pemilik Stok</h2>
                <div class="row g-3">
                    <div class="col-md-5">
                        <label for="reservation-target" class="form-label">Pemilik baru</label>
                        <select id="reservation-target" name="customer_id" class="form-select" required>
                            <option value="">Pilih pemilik</option>
                            <option value="general" @selected(old('customer_id') === 'general')>Umum</option>
                            @foreach($masterCustomers as $customer)
                                <option value="{{ $customer->id }}" @selected((string) old('customer_id') === (string) $customer->id)>{{ $customer->code }} · {{ $customer->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-7">
                        <label for="reservation-reason" class="form-label">Alasan perubahan</label>
                        <textarea id="reservation-reason" name="reason" class="form-control" rows="2" required maxlength="1000">{{ old('reason') }}</textarea>
                    </div>
                </div>
                <div class="plan-inline-actions mt-3">
                    <button class="btn btn-primary" name="reservation_action" value="change">Simpan Perubahan</button>
                    <button type="button" class="btn btn-outline-secondary" data-close-reservation hidden>Tutup</button>
                </div>
            </fieldset>
        @else
            <div class="plan-panel-body"><p class="plan-help">Pengubahan memerlukan hak Kelola Reservasi Customer.</p></div>
        @endif
    </form><div class="plan-panel-body">{{ $boxes->links('pagination::bootstrap-5') }}<p class="plan-help">{{ number_format($boxes->total(),0,',','.') }} box sesuai filter. Customer pemilik berbeda dari tujuan delivery.</p></div></section>
</div>
@endsection
@section('scripts')<script src="{{ asset('js/pages/export-customer-stock.js') }}?v={{ filemtime(public_path('js/pages/export-customer-stock.js')) }}" defer></script>@endsection
