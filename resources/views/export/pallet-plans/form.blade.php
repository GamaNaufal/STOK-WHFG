@extends('shared.layouts.app')
@section('title', 'Susun Perencanaan Pallet')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-pallet-planning.css') }}?v={{ filemtime(public_path('css/pages/export-pallet-planning.css')) }}">
@endsection
@section('content')
@php
    $onlyRevision = !auth()->user()->canAccess('export_pallet_edit') && auth()->user()->canAccess('export_fulfillment_revise');
    $canViewDelivery = auth()->user()->canAccess('export_delivery_plans');
    $canViewPlacement = ($confirmation || $pendingReturns) && auth()->user()->canAccess('export_fulfillment');
    $palletBootstrap = ['catalog' => $catalog, 'locations' => $locations, 'rows' => old('pallets', $rows) ?: [['items' => []]],
        'positions' => collect($rows)->pluck('position', 'id'), 'confirmation' => $confirmation, 'printLinks' => $palletPrintLinks,
        'active' => request()->integer('active'), 'selected' => (int) old('selected', 0), 'pendingReturns' => $pendingReturns,
        'revisionLocations' => collect($rows)->whereIn('id', $revisionRows)->pluck('master_location_id', 'id'),
        'onlyRevision' => $onlyRevision];
@endphp
@section('pallet-planning-progress')
    <div class="pallet-plan-progress">
        <strong><span id="pallet-confirmed-count">{{ count($confirmation) }}</span> dari <span id="pallet-total-count">{{ count($rows) ?: 1 }}</span> pallet dikonfirmasi · <span id="pallet-total-boxes">0</span> box dialokasikan</strong>
        <p id="pallet-editor-status" role="status" aria-live="polite"></p>
        <p id="pallet-save-help"></p>
    </div>
@endsection
@section('pallet-planning-actions')
    <div class="pallet-page-actions">
        @if($canViewDelivery || $canViewPlacement)
        <div class="plan-inline-actions">
            @if($canViewDelivery)
                <a class="btn btn-sm btn-link" href="{{ route('export.delivery-plans.show', $delivery) }}">Lihat rencana delivery</a>
            @endif
            @if($canViewPlacement)
                <a class="btn btn-sm btn-link" href="{{ route('export.fulfillment.placement-queue', ['delivery' => $delivery->id]) }}">Lihat Antrean Penempatan</a>
            @endif
        </div>
        @endif
        <div class="plan-inline-actions">
            @include('export.pallet-plans.print-all', ['compact' => true])
            <button class="btn btn-sm btn-outline-primary" type="submit" form="pallet-planning-form" name="action" value="{{ $onlyRevision ? 'revision_draft' : 'draft' }}" id="pallet-save-draft" data-permission="{{ $onlyRevision ? 'export_fulfillment_revise' : 'export_pallet_edit' }}">Simpan draft</button>
            <button class="btn btn-sm btn-primary" type="submit" form="pallet-planning-form" name="action" value="confirm_all" id="pallet-finalize" data-permission="export_pallet_finalize" disabled>Konfirmasi Semua</button>
        </div>
    </div>
@endsection
<div class="delivery-plan-page" id="pallet-planning-editor">
    @include('export.pallet-plans.header', ['editorHeader' => true])
    @if($pendingReturns)<p class="alert alert-warning" role="status">{{ \App\Services\ExportPalletReturnService::PENDING }}</p>@endif
    @if($planning?->status === 'cancelled')<p class="alert alert-info py-2">Reservasi sebelumnya sudah dilepas. Periksa lokasi sebelum menggunakan pembagian ini kembali.</p>@endif
    @if(!$locations)<p class="alert alert-info py-2">Belum ada lokasi ekspor. Lengkapi Master Lokasi Ekspor untuk finalisasi. Draft tetap dapat disimpan.</p>@endif
    <form method="POST" action="{{ route('export.pallet-plans.update', $delivery) }}" id="pallet-planning-form" novalidate>
        @csrf @method('PUT')
        <input type="hidden" name="revision" value="{{ old('revision', $planning?->revision ?? 0) }}">
        <input type="hidden" name="delivery_revision" value="{{ old('delivery_revision', $delivery->revision) }}">
        <input type="hidden" name="keep_positions" value="1">
        <input type="hidden" name="selected" id="pallet-selected">
        <input type="hidden" name="pallets_json" id="pallets-json">
        <div class="pallet-workspace" id="pallet-workspace">
            <section class="plan-panel pallet-parts-panel" aria-labelledby="allocation-title">
                <div class="pallet-panel-heading"><h2 id="allocation-title">Kebutuhan part</h2><p id="pallet-part-instruction">Klik part untuk menambahkan ke pallet aktif.</p></div>
                <div class="pallet-part-tools">
                    <label class="form-label" for="pallet-part-search">Cari nomor part</label>
                    <div class="pallet-search-controls"><input class="form-control" id="pallet-part-search" type="search" autocomplete="off" placeholder="Ketik nomor part"><button class="btn btn-outline-secondary" type="button" id="pallet-clear-search" aria-label="Bersihkan pencarian part">Bersihkan</button></div>
                    <label class="pallet-filter-label"><input class="form-check-input" type="checkbox" id="pallet-incomplete-only"> Hanya belum selesai</label>
                    <p id="pallet-part-progress" class="plan-help"></p>
                </div>
                <div class="pallet-parts-scroll" tabindex="0" role="region" aria-label="Kebutuhan part dan sisa box">
                    <table class="pallet-demand-table"><thead><tr><th scope="col">Nomor part</th><th scope="col">Butuh</th><th scope="col">Alokasi</th><th scope="col">Sisa</th></tr></thead><tbody id="allocation-summary">
                        @foreach($summary as $row)
                            <tr data-part-id="{{ $row['key'] }}" data-part-number="{{ $row['part_number'] }}">
                                <th scope="row"><button type="button" class="allocation-pick" data-part-id="{{ $row['key'] }}"><i class="bi bi-plus-circle" aria-hidden="true"></i><span>{{ $row['part_number'] }}{{ ($row['is_not_full'] ?? false) ? ' · Not Full' : '' }}</span></button><small>{{ number_format($row['pcs_per_box'], 0, ',', '.') }} PCS / box</small></th>
                                <td>{{ number_format($row['required'], 0, ',', '.') }}</td><td class="allocation-allocated">{{ number_format($row['allocated'], 0, ',', '.') }}</td>
                                <td class="allocation-remaining">{{ $row['remaining'] < 0 ? 'Lebih ' : '' }}{{ number_format(abs($row['remaining']), 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody></table>
                    <p id="pallet-parts-empty" class="pallet-empty-filter" hidden>Tidak ada part yang cocok.</p>
                </div>
            </section>
            <section class="plan-panel pallet-editor-panel" aria-labelledby="pallet-editor-title">
                <div class="pallet-panel-heading pallet-editor-heading">
                    <h2 id="pallet-editor-title">Susunan pallet</h2>
                    <div class="pallet-bulk-add">
                        <label for="pallet-add-count" class="visually-hidden">Jumlah pallet ditambahkan</label>
                        <input class="form-control form-control-sm pallet-add-count" id="pallet-add-count" type="number" min="1" max="500" step="1" value="1">
                        <button class="btn btn-sm btn-outline-primary" type="button" id="pallet-add">Tambah pallet</button>
                    </div>
                </div>
                <div class="pallet-navigation">
                    <div class="pallet-active-toolbar">
                        <label for="pallet-active" class="form-label mb-0">Pallet aktif</label>
                        <div class="plan-inline-actions">
                            <button class="btn btn-sm btn-primary" type="submit" name="action" value="confirm" id="pallet-confirm" data-permission="export_pallet_finalize" disabled>Konfirmasi Pallet Siap</button>
                            @if($palletPrintLinks)
                                <a class="btn btn-sm btn-outline-primary" id="pallet-print-active" target="_blank" rel="noopener"
                                    data-bs-toggle="modal" data-bs-target="#pallet-print-modal" hidden>Cetak pallet</a>
                            @endif
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="pallet-unconfirm" hidden>Batalkan konfirmasi</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="pallet-revise" hidden>Revisi Pallet</button>
                        </div>
                    </div>
                    <div class="pallet-picker">
                        <button type="button" class="btn btn-outline-secondary" id="pallet-previous" aria-label="Pallet sebelumnya"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
                        <select data-search-select class="form-select" id="pallet-active"></select>
                        <button type="button" class="btn btn-outline-secondary" id="pallet-next" aria-label="Pallet berikutnya"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
                    </div>
                    <p class="plan-help" id="pallet-action-status" role="status" aria-live="polite"></p>
                </div>
                <div id="planned-pallets" class="pallet-editor-scroll"></div>
            </section>
        </div>
    </form>
    <form method="POST" id="pallet-unconfirm-form">@csrf<input type="hidden" name="revision" value="{{ $planning?->revision ?? 0 }}"></form>
    <template id="planned-pallet-template"><section class="planned-pallet"><div class="pallet-card-heading"><h3 class="pallet-title"></h3><x-export-pallet-load class="pallet-box-count" :boxes="0" aria-live="polite" /><button class="btn btn-sm btn-outline-danger pallet-remove" type="button">Hapus pallet</button></div><div class="pallet-location-field"><label class="form-label pallet-location-label">Lokasi pallet</label><input type="hidden" class="pallet-location"><input type="search" class="form-control pallet-location-search" placeholder="Ketik lokasi, misalnya A1" autocomplete="off"><p class="pallet-location-choice" aria-live="polite"></p><p class="plan-help">Lokasi direservasi saat pallet dikonfirmasi.</p></div><div class="pallet-items"></div><div class="pallet-card-footer"><button type="button" class="btn btn-outline-primary pallet-add-part">Tambah part manual</button></div><p class="pallet-errors" aria-live="polite"></p></section></template>
    <template id="pallet-item-template"><div class="pallet-item"><div class="pallet-item-part"><label class="form-label pallet-part-label">Nomor part</label><select data-search-select class="form-select pallet-part"><option value="">Pilih nomor part</option></select><small class="pallet-capacity">—</small></div><div class="pallet-item-quantity"><label class="form-label pallet-quantity-label">Jumlah box</label><input class="form-control pallet-quantity" type="number" min="1" max="4294967295" step="1" inputmode="numeric"><button class="pallet-fill-remaining" type="button" disabled>Alokasikan sisa</button></div><button class="btn btn-sm btn-outline-danger pallet-remove-part" type="button" aria-label="Hapus part"><i class="bi bi-trash" aria-hidden="true"></i></button><div class="pallet-item-progress"><span>Butuh <strong class="pallet-item-required">—</strong></span><span>Alokasi <strong class="pallet-item-allocated">—</strong></span><span class="pallet-item-remainder">Sisa <strong class="pallet-item-remaining">—</strong></span></div></div></template>
    <script type="application/json" id="pallet-bootstrap">@json($palletBootstrap)</script>
    <noscript><div class="alert alert-warning">Aktifkan JavaScript untuk menyusun pallet.</div></noscript>
</div>
@if($palletPrintLinks) @include('export.pallet-plans.print-modal') @endif
@endsection
@section('scripts')@vite('resources/js/export-pallet-planning.js')@endsection
