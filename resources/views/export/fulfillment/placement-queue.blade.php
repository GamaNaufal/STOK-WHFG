@extends('shared.layouts.app')
@section('title', 'Antrean Penempatan Ekspor')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-fulfillment.css') }}">
@endsection

@section('content')
<div class="delivery-plan-page fulfillment-page export-placement-queue">
    <header class="plan-header">
        <div>
            <a class="plan-back" href="{{ route('export.fulfillment.index') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Delivery Schedule Ekspor</a>
            <h1>Antrean Penempatan</h1>
            <p>Lihat ketersediaan stok per pallet dan mulai persiapan ketika kebutuhan pallet lengkap.</p>
        </div>
        <div class="plan-inline-actions">
            @if($deliveryId)<a class="btn btn-outline-secondary" href="{{ route('export.fulfillment.placement-queue') }}">Semua delivery</a>@endif
            <a class="btn btn-outline-primary" href="{{ request()->fullUrl() }}">Perbarui</a>
        </div>
    </header>
    @if($errors->any())
        <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif
    @forelse($entries as $entry)
        @php($delivery = $entry['delivery'])
        <section class="plan-panel mb-3" aria-labelledby="placement-delivery-{{ $delivery->id }}">
            <div class="plan-panel-heading">
                <div>
                    <h2 id="placement-delivery-{{ $delivery->id }}"><a href="{{ route('export.fulfillment.show', $delivery) }}">{{ $delivery->plan_code }}</a></h2>
                    <p class="plan-help mb-0">{{ $delivery->customer_name }} · {{ $delivery->delivery_deadline->format('d/m/Y') }}</p>
                </div>
                <strong>{{ $entry['count'] ? $entry['count'].' antrean penempatan' : 'Belum ada antrean penempatan' }}</strong>
            </div>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-labelledby="placement-delivery-{{ $delivery->id }}">
                <table class="table plan-table">
                    <thead><tr><th scope="col">Pallet tujuan</th><th scope="col">Ketersediaan stok</th><th scope="col">Status persiapan</th><th scope="col">Aksi</th></tr></thead>
                    <tbody>
                    @forelse($entry['pallets'] as $row)
                        @php($pallet = $row['pallet'])
                        <tr>
                            <th scope="row">Pallet {{ $pallet->position }}<small class="fulfillment-customer">{{ $pallet->location_code ?? 'Lokasi belum ditentukan' }}</small></th>
                            <td>
                                <strong>{{ $row['available'] }} / {{ $row['required'] }} box</strong>
                                @if($row['required'])
                                    <progress class="d-block w-100 mt-1" value="{{ $row['available'] }}" max="{{ $row['required'] }}" aria-label="Ketersediaan stok pallet {{ $pallet->position }} untuk {{ $delivery->plan_code }}"></progress>
                                @endif
                            </td>
                            <td>
                                @if($row['paused']) <span>Menunggu perencanaan</span>
                                @elseif($row['tasks']->isEmpty() && $row['required'] > 0 && $row['reserved'] === $row['required']) <span>Penempatan selesai</span>
                                @elseif($row['tasks']->isEmpty()) <span>Menunggu stok</span>
                                @else
                                    @foreach($row['tasks'] as $task)
                                        <div>{{ $task['count'] }} box · {{ $task['notice'] && !$task['notice']->acknowledged_at ? 'Menunggu tinjauan FIFO' : ($task['started'] ? 'Persiapan berlangsung' : 'Menunggu penempatan') }}</div>
                                    @endforeach
                                @endif
                            </td>
                            <td>
                                @unless($row['paused'])
                                    @foreach($row['tasks'] as $task)
                                        @php($notice = $task['notice'])
                                        @if($notice?->acknowledged_at && auth()->user()->canAccessRoute('export.receiving.transactions.recommendation'))
                                            <div class="plan-inline-actions mb-1">
                                                @if($task['fingerprint'] && auth()->user()->canAccessRoute('export.fulfillment.placement.start'))
                                                    <form method="POST" action="{{ route('export.fulfillment.placement.start', [$notice, $pallet]) }}">
                                                        @csrf
                                                        <input type="hidden" name="fingerprint" value="{{ $task['fingerprint'] }}">
                                                        <button class="btn btn-sm btn-primary" type="submit" aria-label="Mulai persiapan pallet {{ $pallet->position }} untuk {{ $delivery->plan_code }}">Mulai Persiapan</button>
                                                    </form>
                                                @endif
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('export.fulfillment.placement.show', [$notice, $pallet]) }}">{{ $task['started'] ? 'Atur Penempatan' : 'Lihat box' }}</a>
                                            </div>
                                        @elseif($notice && auth()->user()->canAccess('export_pallet_plans'))
                                            <a class="btn btn-sm btn-outline-primary mb-1" href="{{ route('export.pallet-plans.show', [$delivery, 'review_stock' => 1]) }}">Tinjau FIFO</a>
                                        @elseif(!$notice && auth()->user()->canAccess('export_stock_input'))
                                            <a class="btn btn-sm btn-outline-primary mb-1" href="{{ route('export.fulfillment.placement-legacy', $pallet) }}">Atur Penempatan</a>
                                        @endif
                                    @endforeach
                                @endunless
                            </td>
                        </tr>
                    @empty<tr><td colspan="4" class="plan-empty">Pallet belum direncanakan.</td></tr>@endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @empty
        <div class="plan-panel plan-panel-body">Belum ada delivery dengan antrean atau progres penempatan yang aktif.</div>
    @endforelse
    @if($deliveries->hasPages()){{ $deliveries->links('pagination::bootstrap-5') }}@endif
</div>
@endsection
