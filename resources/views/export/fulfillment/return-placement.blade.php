@extends('shared.layouts.app')
@section('title', 'Penempatan Pengembalian Box')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-fulfillment.css') }}">
@endsection

@section('content')
<div class="delivery-plan-page">
    <header class="plan-header">
        <div>
            <a class="plan-back" href="{{ route('export.fulfillment.placement-queue', ['delivery' => $delivery->id]) }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Antrean Penempatan</a>
            <h1>Penempatan Pengembalian Box</h1>
            <p>{{ $delivery->plan_code }} · {{ $delivery->customer_name }} · Pallet {{ $position }}</p>
        </div>
    </header>
    @if($errors->any())<div class="alert alert-danger" role="alert">@foreach($errors->all() as $error)<p class="mb-1">{{ $error }}</p>@endforeach</div>@endif
    @forelse($groups as $key => $group)
        @php
            $first = $group->first();
            $recommended = $recommendations->get($key)['spare_default_destination'] ?? '';
            $original = $pallets->firstWhere('id', $first->original_pallet_id);
            $originalFits = $original && ($original->spareBoxLimit() === null
                || $original->boxes_count + $group->count() <= $original->spareBoxLimit());
            $choice = $originalFits ? 'pallet:'.$original->id : $recommended;
        @endphp
        <section class="plan-panel mb-3" aria-labelledby="return-group-{{ $first->id }}">
            <div class="plan-panel-heading">
                <div>
                    <h2 id="return-group-{{ $first->id }}">{{ $first->box->part_number }} · {{ $first->box->pcs_quantity }} PCS/box</h2>
                    @if($first->originalPallet)<p class="plan-help mb-0">Lokasi sebelum picking · {{ $first->originalPallet->location_code }}</p>@endif
                </div>
                <strong>{{ $group->count() }} box</strong>
            </div>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-labelledby="return-group-{{ $first->id }}">
                <table class="table plan-table">
                    <thead><tr><th scope="col">ID Box</th><th scope="col">Pertama diterima</th><th scope="col">Posisi tercatat</th></tr></thead>
                    <tbody>@foreach($group->sortBy(fn ($row) => [$row->box->first_received_at, $row->box->id]) as $row)
                        <tr><th scope="row">{{ $row->box->box_number }}</th><td>{{ $row->box->first_received_at->format('d/m/Y H:i') }}</td><td>{{ $row->box->currentPallet?->display_name }} · {{ $row->box->currentPallet?->location_code }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
            @if(auth()->user()->canAccessRoute('export.fulfillment.returns.confirm'))
                <form method="POST" action="{{ route('export.fulfillment.returns.confirm', [$delivery, $position]) }}" class="plan-panel-body">
                    @csrf
                    @foreach($group as $row)<input type="hidden" name="returns[]" value="{{ $row->id }}">@endforeach
                    <input type="hidden" name="fingerprint" value="{{ $returns->fingerprint($group) }}">
                    <label class="form-label" for="return-destination-{{ $first->id }}">Tujuan penempatan</label>
                    <select class="form-select" id="return-destination-{{ $first->id }}" name="destination" required>
                        <option value="">Pilih pallet cadangan atau lokasi kosong</option>
                        <optgroup label="Pallet cadangan">
                            @foreach($pallets as $pallet)
                                @php($destination = 'pallet:'.$pallet->id)
                                @if($pallet->spareBoxLimit() === null || $pallet->boxes_count + $group->count() <= $pallet->spareBoxLimit())
                                    <option value="{{ $destination }}" @selected($choice === $destination)>{{ $pallet->location_code }} · {{ $pallet->number }}{{ $destination === $recommended ? ' · Saran penempatan' : '' }}{{ $pallet->id === $original?->id ? ' · Pallet sebelum picking' : '' }}</option>
                                @endif
                            @endforeach
                        </optgroup>
                        <optgroup label="Lokasi kosong">@foreach($locations as $location)<option value="location:{{ $location->id }}">{{ $location->code }}{{ $location->code === $first->originalPallet?->location_code ? ' · Lokasi sebelum picking' : '' }}</option>@endforeach</optgroup>
                    </select>
                    <div class="form-check mt-3 mb-3">
                        <input class="form-check-input" id="return-placed-{{ $first->id }}" type="checkbox" name="placed" value="1" required>
                        <label class="form-check-label" for="return-placed-{{ $first->id }}">Seluruh box dalam kelompok ini sudah berada di tujuan yang saya pilih.</label>
                    </div>
                    <button class="btn btn-primary" type="submit">Konfirmasi penempatan {{ $group->count() }} box</button>
                </form>
            @endif
        </section>
    @empty
        <p class="alert alert-success" role="status">Seluruh box pengembalian dari pallet ini sudah ditempatkan.</p>
    @endforelse
</div>
@endsection
