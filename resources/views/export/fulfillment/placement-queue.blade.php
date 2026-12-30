@extends('shared.layouts.app')
@section('title', 'Antrean Penempatan Ekspor')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-fulfillment.css') }}?v={{ filemtime(public_path('css/pages/export-fulfillment.css')) }}">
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
    @if($returnEntries->isNotEmpty())
        <section class="plan-panel mb-3" aria-labelledby="return-queue-title">
            <div class="plan-panel-heading"><div><h2 id="return-queue-title">Antrean Pengembalian</h2><p class="plan-help mb-0">Selesaikan pengembalian sebelum melanjutkan perencanaan RD terkait.</p></div></div>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-labelledby="return-queue-title">
                <table class="table plan-table">
                    <thead><tr><th scope="col">Rencana delivery</th><th scope="col">Pallet asal</th><th scope="col">Menunggu pengembalian</th><th scope="col">Aksi</th></tr></thead>
                    <tbody>@foreach($returnEntries as $entry)
                        <tr>
                            <th scope="row">{{ $entry->delivery->plan_code }}<small class="fulfillment-customer">{{ $entry->delivery->customer_name }}</small></th>
                            <td>Pallet {{ $entry->pallet_position }}</td>
                            <td>{{ $entry->box_count }} box</td>
                            <td><a class="btn btn-sm btn-primary" href="{{ route('export.fulfillment.returns.show', [$entry->delivery, $entry->pallet_position]) }}">{{ auth()->user()->canAccessRoute('export.fulfillment.returns.confirm') ? 'Mulai Penempatan' : 'Lihat Box' }}</a></td>
                        </tr>
                    @endforeach</tbody>
                </table>
            </div>
        </section>
    @endif
    @forelse($entries as $entry)
        @php($delivery = $entry['delivery'])
        <details class="plan-panel mb-3 placement-disclosure placement-delivery">
            <summary class="plan-panel-heading placement-delivery-summary">
                <span class="placement-delivery-name">
                    <span id="placement-delivery-{{ $delivery->id }}" role="heading" aria-level="2">
                        <a href="{{ route('export.fulfillment.show', $delivery) }}">{{ $delivery->plan_code }}</a>
                        @if(auth()->user()->canAccess('export_pallet_calibrate'))
                            <a class="btn btn-sm btn-outline-primary ms-2" href="{{ route('export.fulfillment.calibration.edit', $delivery) }}"
                               aria-label="Kalibrasi {{ $delivery->plan_code }}">Kalibrasi</a>
                        @endif
                    </span>
                    <span class="plan-help">{{ $delivery->customer_name }} · {{ $delivery->delivery_deadline->format('d/m/Y') }}</span>
                </span>
                <strong class="placement-delivery-count">{{ $entry['count'] ? $entry['count'].' antrean penempatan' : 'Belum ada antrean penempatan' }}</strong>
                <i class="bi bi-chevron-down placement-chevron" aria-hidden="true"></i>
            </summary>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-labelledby="placement-delivery-{{ $delivery->id }}">
                <table class="table plan-table placement-pallet-table">
                    <thead><tr><th scope="col">Pallet tujuan</th><th scope="col">Ketersediaan stok</th><th scope="col">Status persiapan</th><th scope="col">Aksi</th></tr></thead>
                    <tbody>
                    @forelse($entry['pallets'] as $row)
                        @php($pallet = $row['pallet'])
                        <tr>
                            <th scope="row">Pallet {{ $pallet->position }}<small class="fulfillment-customer">{{ $pallet->location_code ?? 'Lokasi belum ditentukan' }}</small></th>
                            <td>
                                @if($row['parts']->isNotEmpty())
                                    <details class="placement-disclosure placement-stock-details">
                                        <summary>
                                            <span class="placement-stock-total">
                                                <span class="visually-hidden">Rincian Pallet {{ $pallet->position }} untuk {{ $delivery->plan_code }}. Stok tersedia</span>
                                                <strong>{{ $row['available'] }} / {{ $row['required'] }} box</strong>
                                                @if($row['required'])
                                                    <progress value="{{ $row['available'] }}" max="{{ $row['required'] }}" aria-hidden="true"></progress>
                                                @endif
                                            </span>
                                            <i class="bi bi-chevron-down placement-chevron" aria-hidden="true"></i>
                                        </summary>
                                        <ul class="placement-stock-parts">
                                            @foreach($row['parts'] as $part)
                                                <li>
                                                    <strong>{{ $part['part_number'] }}</strong>
                                                    <small>{{ number_format($part['pcs_per_box'], 0, ',', '.') }} PCS / box</small>
                                                    <dl class="placement-stock-progress">
                                                        <dt>Stok tersedia</dt>
                                                        <dd>{{ $part['available'] }} / {{ $part['required'] }} box</dd>
                                                        <dt>Direservasi</dt>
                                                        <dd>{{ $part['reserved'] }} box</dd>
                                                        <dt>Sudah ditempatkan</dt>
                                                        <dd>{{ $part['placed'] }} / {{ $part['required'] }} box</dd>
                                                    </dl>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @else
                                    <strong>{{ $row['available'] }} / {{ $row['required'] }} box</strong>
                                @endif
                            </td>
                            <td>
                                @if($row['paused']) <span>Menunggu perencanaan</span>
                                @elseif($row['tasks']->isEmpty() && $row['required'] > 0 && $row['placed'] === $row['required']) <span>Penempatan selesai</span>
                                @elseif($row['tasks']->isEmpty()) <span>Menunggu stok</span>
                                @else
                                    @foreach($row['tasks'] as $task)
                                        @if($task['notice']?->automatic_preparation && $row['reserved'] < $row['required'])
                                            <div>{{ $row['reserved'] }} box direservasi · Menunggu {{ $row['required'] - $row['reserved'] }} box</div>
                                            @continue
                                        @endif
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
        </details>
    @empty
        @if($returnEntries->isEmpty())
            <div class="plan-panel plan-panel-body">Belum ada delivery dengan antrean atau progres penempatan yang aktif.</div>
        @endif
    @endforelse
    @if($deliveries->hasPages()){{ $deliveries->links('pagination::bootstrap-5') }}@endif
</div>
@endsection
