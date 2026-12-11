@extends('shared.layouts.app')
@section('title', 'Penyesuaian Revisi Delivery')
@section('styles')<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">@endsection
@section('content')
<div class="delivery-plan-page">
    <header class="plan-header">
        <div>
            <a class="plan-back" href="{{ route('export.delivery-plans.show', $delivery) }}">← Rencana Delivery</a>
            <h1>Penyesuaian Revisi Delivery</h1>
            <p>{{ $delivery->plan_code }} · {{ $delivery->customer_name }}</p>
        </div>
        @if(auth()->user()->canAccess('export_delivery_edit'))
            <a class="btn btn-outline-primary" href="{{ route('export.delivery-plans.edit', $delivery) }}">Ubah Usulan</a>
        @endif
    </header>
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif
    <p class="alert alert-warning" role="status">Rencana lama masih berlaku. Selesaikan penyesuaian berikut untuk menerapkan revisi.</p>
    <section class="plan-panel">
        <div class="plan-panel-heading"><h2>Usulan Rencana</h2></div>
        <div class="plan-panel-body">
            <dl class="mb-0">
                <dt>Kode dan Customer</dt><dd>{{ $revision->proposal['plan_code'] }} · {{ $revision->proposal['customer_name'] }}</dd>
                <dt>Batas Pengiriman</dt><dd>{{ $revision->proposal['delivery_deadline'] }}</dd>
                @if($revision->proposal['reason'])<dt>Alasan</dt><dd>{{ $revision->proposal['reason'] }}</dd>@endif
                <dt>Pallet yang Terdampak</dt><dd>{{ $impact['pallets']->only($impact['affected'])->map(fn ($pallet) => 'Pallet '.$pallet->position)->implode(', ') }}</dd>
            </dl>
        </div>
        @if($impact['changes'])
            <div class="plan-table-scroll" role="region" tabindex="0" aria-label="Perubahan jumlah box per pallet">
                <table class="table plan-table">
                    <thead><tr><th scope="col">Pallet</th><th scope="col">Part</th><th scope="col">PCS / Box</th><th scope="col">Sebelum</th><th scope="col">Sesudah</th></tr></thead>
                    <tbody>@foreach($impact['changes'] as $change)
                        <tr><td>{{ $impact['pallets']->get($change['pallet_id'])->position }}</td>
                            <th scope="row">{{ $change['part'] }}</th><td>{{ $change['pcs'] }}</td>
                            <td>{{ $change['before'] }}</td><td>{{ $change['after'] }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
        @endif
    </section>
    @if($impact['selected']->isNotEmpty())
        <section class="plan-panel">
            <div class="plan-panel-heading"><h2>Box yang Perlu Disesuaikan</h2></div>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-label="Pelepasan dan pengembalian box">
                <table class="table plan-table">
                    <thead><tr><th scope="col">ID Box</th><th scope="col">Pallet Tujuan Lama</th><th scope="col">Posisi Tercatat</th><th scope="col">Tindakan</th></tr></thead>
                    <tbody>
                        @foreach(['Wajib Pengembalian Fisik' => $impact['returns'], 'Lepas Reservasi, Posisi Tetap' => $impact['released']] as $action => $boxes)
                            @foreach($boxes as $box)
                                <tr><th scope="row">{{ $box->box_number }}</th><td>Pallet {{ $box->plannedItem->pallet->position }}</td>
                                    <td>{{ $box->stockBox?->currentPallet?->location_code ?? 'Belum ditempatkan' }}</td><td>{{ $action }}</td></tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    @if($impact['blocks'])
        <div class="alert alert-warning" role="status">
            <ul class="mb-0">@foreach($impact['blocks'] as $palletId => $message)
                <li>Pallet {{ $impact['pallets']->get($palletId)->position }}, {{ $message }}</li>
            @endforeach</ul>
        </div>
    @elseif(auth()->user()->canAccess('export_fulfillment_revise'))
        <form class="plan-panel plan-panel-body" method="POST" action="{{ route('export.delivery-plans.revision-apply', [$delivery, $revision]) }}">
            @csrf
            <input type="hidden" name="fingerprint" value="{{ $impact['fingerprint'] }}">
            @if($impact['returns']->isNotEmpty())
                @include('export.fulfillment.return-fields', ['returns' => $impact['returns']])
            @endif
            <button class="btn btn-primary" type="submit">Terapkan Revisi</button>
        </form>
    @endif
    @if(auth()->user()->canAccess('export_delivery_edit'))
        <form method="POST" action="{{ route('export.delivery-plans.revision-discard', [$delivery, $revision]) }}">
            @csrf @method('DELETE')
            <button class="btn btn-outline-secondary" type="submit">Batalkan Usulan Revisi</button>
        </form>
    @endif
</div>
@endsection
