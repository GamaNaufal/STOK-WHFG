@extends('shared.layouts.app')
@section('title', 'Kalibrasi Pallet · '.$delivery->plan_code)
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-calibration.css') }}?v={{ filemtime(public_path('css/pages/export-calibration.css')) }}">
@endsection

@section('content')
<div class="delivery-plan-page calibration" id="calibration"
     data-preview="{{ route('export.fulfillment.calibration.preview', $delivery) }}"
     data-save="{{ route('export.fulfillment.calibration.save', $delivery) }}">
    @csrf
    <header class="plan-header">
        <div>
            <a class="plan-back" href="{{ route('export.fulfillment.placement-queue', ['delivery' => $delivery]) }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Antrean Penempatan</a>
            <h1>Kalibrasi Pallet</h1>
            <p><strong>{{ $delivery->plan_code }}</strong> · {{ $delivery->customer_name }} · {{ $delivery->delivery_deadline->format('d/m/Y') }}</p>
        </div>
        @if($state['boxes'])
            <div class="plan-inline-actions">
                <button class="btn btn-outline-primary" id="optimize" type="button"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Kalibrasi Otomatis</button>
                <button class="btn btn-primary" id="save-calibration" type="button" disabled>Simpan Kalibrasi</button>
            </div>
        @endif
    </header>
    @if($state['locked'])
        <details class="plan-panel plan-panel-body mb-3">
            <summary>{{ count($state['locked']) }} pallet terkunci</summary>
            <ul class="mt-2 mb-0">
                @foreach($state['locked'] as $locked)
                    <li>Pallet {{ $locked['position'] }} · {{ $locked['location'] ?? 'Tanpa lokasi' }} · {{ $locked['reason'] }}</li>
                @endforeach
            </ul>
        </details>
    @endif
    @if(!$state['boxes'])
        <p class="plan-panel plan-panel-body">Belum ada ID Box tereservasi yang dapat dipindahkan pada RD ini.</p>
    @else
        <section class="plan-panel mb-3 plan-panel-body">
            <div id="cal-metrics" class="cal-metrics"></div>
            <details class="mt-3"><summary>Kebutuhan per part · pallet yang dapat diubah</summary>
                <div class="plan-table-scroll"><table class="table plan-table">
                    <thead><tr><th>Nomor part</th><th>PCS/box</th><th>Butuh</th><th>Reservasi</th><th>Sisa</th></tr></thead>
                    <tbody id="cal-demand"></tbody>
                </table></div>
            </details>
        </section>
        <div id="cal-message" tabindex="-1" role="status" aria-live="polite"></div>
        <div class="cal-grid">
            <section class="plan-panel">
                <div class="plan-panel-heading">
                    <h2>Pallet tujuan</h2>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="add-pallet">Tambah pallet</button>
                </div>
                <div id="cal-targets"></div>
            </section>
            <section class="plan-panel">
                <div class="plan-panel-heading"><h2>Daftar box tereservasi</h2>
                    <span class="plan-help" id="cal-count"></span>
                </div>
                <div class="plan-panel-body">
                    <label for="cal-search" class="form-label">Cari ID Box, nomor part, pallet asal, atau lokasi</label>
                    <input type="search" class="form-control" id="cal-search" placeholder="Ketik untuk mencari" autocomplete="off">
                    <div class="cal-actions mt-2">
                        <select class="form-select" id="cal-filter" aria-label="Filter pallet tujuan"></select>
                        <button class="btn btn-outline-secondary" id="clear-selection" type="button">Hapus pilihan</button>
                    </div>
                    <div class="cal-actions mt-3">
                        <strong id="selected-count" aria-live="polite"></strong>
                        <select class="form-select" id="move-target" aria-label="Pindahkan ke pallet"></select>
                        <button class="btn btn-primary" id="move-boxes" type="button">Pindahkan</button>
                    </div>
                </div>
                <div class="plan-table-scroll cal-list" tabindex="0" role="region" aria-label="Daftar ID Box">
                    <table class="table plan-table mb-0">
                        <thead><tr><th><input id="check-visible" type="checkbox" aria-label="Pilih semua hasil pencarian"></th>
                            <th>ID Box</th><th>Nomor part</th><th>PCS</th><th>Tujuan</th></tr></thead>
                        <tbody id="cal-boxes"></tbody>
                    </table>
                </div>
                <p class="plan-help m-3">Pilihan tetap tersimpan saat mencari. Kalibrasi mengubah tujuan reservasi. Konfirmasikan perpindahan fisik di Antrean Penempatan.</p>
            </section>
        </div>
        <script type="application/json" id="cal-data">@json($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)</script>
        @vite('resources/js/export-calibration.js')
    @endif
</div>
@endsection
