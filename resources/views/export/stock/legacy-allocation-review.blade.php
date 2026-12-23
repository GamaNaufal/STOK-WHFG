@extends('shared.layouts.app')
@section('title', 'Tinjauan Alokasi Lama')
@section('styles')
    <link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
@endsection
@section('content')
<div class="delivery-plan-page">
    <a class="plan-back" href="{{ $selected ? route('export.stock.legacy-review') : route('export.stock.index', ['customer_view' => 'reservations']) }}">
        <i class="bi bi-arrow-left" aria-hidden="true"></i> {{ $selected ? 'Daftar Alokasi Lama' : 'Reservasi Customer' }}
    </a>
    <header class="plan-header">
        <div><h1>Tinjauan Alokasi Lama</h1><p>Box Umum yang masih terikat ke delivery customer master ditahan sampai ditinjau.</p></div>
    </header>
    @if($errors->any())
        <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if($selected)
        @php
            $box = $selected->stockBox;
            $planned = $selected->plannedItem->pallet;
            $delivery = $planned->palletPlan->deliveryPlan;
            $canManage = auth()->user()->canAccess('export_stock_customer_manage') && config('export_customer_stock.writes_enabled');
        @endphp
        <section class="plan-panel">
            <div class="plan-panel-heading">
                <div><h2>Box {{ $box->box_number }}</h2><p>{{ $box->part_number }} · {{ $box->pcs_quantity }} PCS</p></div>
            </div>
            <div class="plan-panel-body">
                <dl>
                    <dt>Delivery</dt><dd>{{ $delivery->plan_code }} · {{ $delivery->customer_name }}</dd>
                    <dt>Tujuan</dt><dd>Pallet {{ $planned->position }} · {{ $planned->location_code }}</dd>
                    <dt>Posisi tercatat</dt><dd>{{ $box->currentPallet?->number ?? 'Belum ditempatkan' }}{{ $box->currentPallet ? ' · '.$box->currentPallet->location_code : '' }}</dd>
                </dl>
                @if($requiresReturn)
                    <p class="alert alert-warning">Box sudah masuk proses picking atau penempatan. Untuk melepasnya, periksa posisi fisik dan kembalikan ke pallet cadangan atau lokasi kosong.</p>
                @endif
                @if($canManage)
                    <form method="POST" action="{{ route('export.stock.resolve-legacy', $selected) }}">
                        @csrf
                        <input type="hidden" name="request_token" value="{{ old('request_token', (string) \Illuminate\Support\Str::uuid()) }}">
                        <input type="hidden" name="box_revision" value="{{ $box->revision }}">
                        <input type="hidden" name="pallet_revision" value="{{ $planned->fulfillment_revision }}">
                        <label for="legacy-review-reason" class="form-label">Alasan Keputusan</label>
                        <textarea id="legacy-review-reason" name="reason" class="form-control" required maxlength="1000" rows="2">{{ old('reason') }}</textarea>
                        @if($requiresReturn && $canMove)
                            <div class="my-3">
                                <label for="legacy-review-destination" class="form-label">Tujuan Pengembalian, Jika Melepas Box</label>
                                <select data-search-select id="legacy-review-destination" class="form-select" name="destination">
                                    <option value="">Pilih tujuan</option>
                                    @foreach($pallets->whereNull('export_planned_pallet_id') as $pallet)
                                        <option value="pallet:{{ $pallet->id }}" @selected(old('destination') === 'pallet:'.$pallet->id)>{{ $pallet->number }} · {{ $pallet->location_code }}</option>
                                    @endforeach
                                    @foreach($locations as $location)
                                        <option value="location:{{ $location->id }}" @selected(old('destination') === 'location:'.$location->id)>{{ $location->code }} · Lokasi kosong</option>
                                    @endforeach
                                </select>
                                <label class="form-check-label mt-2"><input class="form-check-input" type="checkbox" name="return_confirmed" value="1"> Saya sudah mengembalikan box ke tujuan yang dipilih.</label>
                            </div>
                        @elseif($requiresReturn)
                            <p class="plan-help">Pelepasan box ini memerlukan izin Revisi Pallet untuk konfirmasi pemindahan fisik.</p>
                        @endif
                        <div class="plan-inline-actions mt-3">
                            <button class="btn btn-primary" name="decision" value="keep">Pertahankan Untuk Customer Delivery</button>
                            <button class="btn btn-outline-secondary" name="decision" value="return" @disabled($requiresReturn && !$canMove)>Kembalikan Ke Umum</button>
                        </div>
                    </form>
                @endif
            </div>
        </section>
    @else
        <section class="plan-panel">
            <div class="plan-table-scroll" role="region" tabindex="0" aria-label="Alokasi lama">
                <table class="table plan-table">
                    <thead><tr><th>ID Box</th><th>Delivery</th><th>Pallet Tujuan</th><th>Posisi Tercatat</th><th>Aksi</th></tr></thead>
                    <tbody>
                        @forelse($allocations as $allocation)
                            @php
                                $box = $allocation->stockBox;
                                $planned = $allocation->plannedItem->pallet;
                                $delivery = $planned->palletPlan->deliveryPlan;
                            @endphp
                            <tr>
                                <th scope="row">{{ $box->box_number }}</th>
                                <td>{{ $delivery->plan_code }}<small class="d-block">{{ $delivery->customer_name }}</small></td>
                                <td>{{ $planned->position }} · {{ $planned->location_code }}</td>
                                <td>{{ $box->currentPallet?->location_code ?? 'Belum ditempatkan' }}</td>
                                <td><a class="btn btn-outline-primary" href="{{ route('export.stock.legacy-review', ['commitment' => $allocation->id]) }}">Tinjau Box</a></td>
                            </tr>
                        @empty
                            <tr><td class="plan-empty" colspan="5">Semua alokasi lama sudah selesai ditinjau.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($allocations->hasPages())<div class="plan-panel-body">{{ $allocations->links('pagination::bootstrap-5') }}</div>@endif
        </section>
    @endif
</div>
@endsection
