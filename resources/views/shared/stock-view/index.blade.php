@extends('shared.layouts.app')

@section('title', 'Lihat Stok - Warehouse FG Yamato')

@section('styles')
@include('shared.stock-view.partials.styles')
<link href="{{ asset('css/stock-view-toolbar.css') }}" rel="stylesheet">
<link href="{{ asset('css/stock-view-results.css') }}?v={{ filemtime(public_path('css/stock-view-results.css')) }}" rel="stylesheet">
<link href="{{ asset('css/stock-bulk-delete.css') }}?v={{ filemtime(public_path('css/stock-bulk-delete.css')) }}" rel="stylesheet">
@endsection

@section('content')
<div class="alert alert-info" role="note">
    Total stok mencakup stok expired. <strong>{{ $summaryExpiredBox }} box / {{ $summaryExpiredPcs }} PCS expired</strong> tidak dapat masuk FIFO sampai di-Handle.
</div>
<div class="row mb-4">
    <div class="col-12">
        <div class="hero-responsive">
            <div>
                <h1 class="h2" style="margin: 0 0 10px 0; font-weight: 700;">
                    <i class="bi bi-eye"></i> Lihat Stok Gudang
                </h1>
                <p style="margin: 0; opacity: 0.95; font-size: 15px;">
                    Pantau ketersediaan stok produk di gudang dengan detail lengkap
                </p>
            </div>
            <div>
                <form method="GET" class="d-flex gap-2">
                    @if($viewMode === 'part' && $groupedByPart->count() > 0)
                        <a data-excel-download href="{{ route('stock-view.export-part', request()->query()) }}" class="btn btn-light btn-lg" style="border-radius: 8px; padding: 12px 28px; font-weight: 600; text-decoration: none;">
                            <i class="bi bi-download"></i> Export Excel
                        </a>
                    @elseif($viewMode === 'box_id' && $groupedByBoxId->count() > 0)
                        <a data-excel-download href="{{ route('stock-view.export-box-id', request()->query()) }}" class="btn btn-light btn-lg" style="border-radius: 8px; padding: 12px 28px; font-weight: 600; text-decoration: none;">
                            <i class="bi bi-download"></i> Export Excel
                        </a>
                    @elseif($viewMode === 'pallet' && $groupedByPallet->count() > 0)
                        <a data-excel-download href="{{ route('stock-view.export-pallet', request()->query()) }}" class="btn btn-light btn-lg" style="border-radius: 8px; padding: 12px 28px; font-weight: 600; text-decoration: none;">
                            <i class="bi bi-download"></i> Export Excel
                        </a>
                    @endif
                </form>
            </div>
        </div>
    </div>
</div>

@include('shared.stock-view.partials.toolbar')
@php
    $canDeleteBoxes = auth()->user()->canAccess('stock_delete_box');
    $canMoveBoxes = auth()->user()->canAccess('stock_box_move_batch');
    $canSelectBoxes = $viewMode === 'box_id' && ($canDeleteBoxes || $canMoveBoxes);
@endphp
@if($canSelectBoxes)
    @include('shared.partials.stock-bulk-delete-dialog', ['routePrefix' => 'stock-view.box-delete-batch', 'moveRoutePrefix' => 'stock-view.box-move-batch'])
@endif

<div class="row mb-4 g-3">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background: #f9fafb; border-radius: 12px;">
            <div class="card-body" style="padding: 24px;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <p class="text-muted mb-2" style="font-size: 13px; font-weight: 600;">Total Part Numbers</p>
                        <h2 class="fw-bold app-summary-value" style="color: #0C7779; margin: 0; font-size: 2.5rem;">{{ $summaryTotalParts }}</h2>
                    </div>
                    <i class="bi bi-tag d-none d-sm-block" style="font-size: 2.5rem; color: #0C7779; opacity: 0.2;"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background: #f9fafb; border-radius: 12px;">
            <div class="card-body" style="padding: 24px;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <p class="text-muted mb-2" style="font-size: 13px; font-weight: 600;">Total Pallet</p>
                        <h2 class="fw-bold app-summary-value" style="color: #005461; margin: 0; font-size: 2.5rem;">{{ $totalPallets }}</h2>
                    </div>
                    <i class="bi bi-layers d-none d-sm-block" style="font-size: 2.5rem; color: #005461; opacity: 0.2;"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background: #f9fafb; border-radius: 12px;">
            <div class="card-body" style="padding: 24px;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <p class="text-muted mb-2" style="font-size: 13px; font-weight: 600;">Total Box</p>
                        <h2 class="fw-bold app-summary-value" style="color: #249E94; margin: 0; font-size: 2.5rem;">{{ (int) $summaryTotalBox }}</h2>
                    </div>
                    <i class="bi bi-box2 d-none d-sm-block" style="font-size: 2.5rem; color: #249E94; opacity: 0.2;"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background: #f9fafb; border-radius: 12px;">
            <div class="card-body" style="padding: 24px;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <p class="text-muted mb-2" style="font-size: 13px; font-weight: 600;">Total PCS</p>
                        <h2 class="fw-bold app-summary-value" style="color: #3BC1A8; margin: 0; font-size: 2.5rem;">{{ $summaryTotalPcs }}</h2>
                    </div>
                    <i class="bi bi-stack d-none d-sm-block" style="font-size: 2.5rem; color: #3BC1A8; opacity: 0.2;"></i>
                </div>
            </div>
        </div>
    </div>
</div>

@php
    $sortQuery = request()->except(['sort', 'page']);
    $sortUrl = function (string $sortKey) use ($sortQuery, $viewMode) {
        return route('stock-view.index', array_merge($sortQuery, [
            'view_mode' => $viewMode,
            'sort' => $sortKey,
        ]));
    };
    $sortToggle = function (string $ascKey, string $descKey) use ($sortMode) {
        if ($sortMode === $ascKey) {
            return $descKey;
        }

        return $ascKey;
    };
    $sortIcon = function (string $currentSort, string $ascKey, string $descKey) {
        if ($currentSort === $ascKey) {
            return 'bi-sort-up';
        }

        if ($currentSort === $descKey) {
            return 'bi-sort-down';
        }

        return 'bi-filter';
    };
@endphp

<div class="row">
    <div class="col-12">
        @if(($viewMode === 'part' && $groupedByPart->count() > 0) || ($viewMode === 'box_id' && $groupedByBoxId->count() > 0) || ($viewMode === 'pallet' && $groupedByPallet->count() > 0) || ($viewMode === 'not_full' && $notFullBoxes->count() > 0))
            <div id="stock-results" tabindex="-1" class="card border-0 shadow-sm stock-results" data-stock-view="{{ $viewMode }}" style="border-radius: 12px; overflow: hidden;">
                <div class="app-section-heading" style="background: linear-gradient(135deg, #0C7779 0%, #249E94 100%);
                            color: white; 
                            padding: 20px 24px; 
                            font-weight: 600;
                            font-size: 15px;">
                    <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                        <div>
                            <i class="bi bi-table"></i> Daftar Stok Tersedia
                        </div>
                        @if($canSelectBoxes)
                            <button type="button" class="btn btn-light" data-bulk-toggle aria-pressed="false" hidden>Pilih Box</button>
                        @endif
                        @if(in_array($viewMode, ['part', 'pallet'], true))
                            <div class="d-flex align-items-center gap-2 flex-wrap justify-content-end">
                                <span style="font-size: 12px; opacity: 0.85; font-weight: 500;">Urut ditambahkan</span>
                                <a href="{{ $sortUrl('created_oldest') }}" class="stock-sort-pill {{ $sortMode === 'created_oldest' ? 'is-active' : '' }}" @if($sortMode === 'created_oldest') aria-current="true" @endif>
                                    <i class="bi bi-hourglass-split"></i>
                                    <span>Terlama</span>
                                </a>
                                <a href="{{ $sortUrl('created_newest') }}" class="stock-sort-pill {{ $sortMode === 'created_newest' ? 'is-active' : '' }}" @if($sortMode === 'created_newest') aria-current="true" @endif>
                                    <i class="bi bi-hourglass-bottom"></i>
                                    <span>Terbaru</span>
                                </a>
                            </div>
                        @endif
                    </div>
                </div>
                @if($canSelectBoxes)
                    @include('shared.partials.stock-bulk-delete-controls')
                @endif

                <div class="table-responsive" tabindex="0" role="region" aria-label="Tabel stok, geser untuk melihat kolom lainnya">
                    <table class="table table-hover mb-0" style="margin-bottom: 0;">
                        <caption class="visually-hidden">Hasil stok berdasarkan {{ ['part' => 'part number', 'box_id' => 'ID Box', 'pallet' => 'pallet', 'not_full' => 'box not full'][$viewMode] ?? $viewMode }}</caption>
                        <thead style="background: #f9fafb; border-bottom: 2px solid #e5e7eb;">
                            <tr>
                                @if($canSelectBoxes)
                                    @include('shared.partials.stock-bulk-delete-cell')
                                @endif
                                @if($viewMode === 'part')
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('part_asc', 'part_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['part_asc', 'part_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-tag"></i>
                                            <span>No Part</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'part_asc', 'part_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">
                                        <a href="{{ $sortUrl($sortToggle('total_box_asc', 'total_box_desc')) }}" class="stock-sort-link is-center {{ in_array($sortMode, ['total_box_asc', 'total_box_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-box2"></i>
                                            <span>Total Box</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'total_box_asc', 'total_box_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">
                                        <a href="{{ $sortUrl($sortToggle('total_pcs_asc', 'total_pcs_desc')) }}" class="stock-sort-link is-center {{ in_array($sortMode, ['total_pcs_asc', 'total_pcs_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-stack"></i>
                                            <span>Total PCS</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'total_pcs_asc', 'total_pcs_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">Aksi</th>
                                @elseif($viewMode === 'box_id')
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('box_number_asc', 'box_number_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['box_number_asc', 'box_number_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-upc-scan"></i>
                                            <span>ID Box</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'box_number_asc', 'box_number_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('part_asc', 'part_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['part_asc', 'part_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-tag"></i>
                                            <span>No Part</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'part_asc', 'part_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('pallet_asc', 'pallet_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['pallet_asc', 'pallet_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-layers"></i>
                                            <span>No Pallet</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'pallet_asc', 'pallet_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">
                                        <a href="{{ $sortUrl($sortToggle('pcs_asc', 'pcs_desc')) }}" class="stock-sort-link is-center {{ in_array($sortMode, ['pcs_asc', 'pcs_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-stack"></i>
                                            <span>PCS</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'pcs_asc', 'pcs_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('location_asc', 'location_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['location_asc', 'location_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-geo-alt"></i>
                                            <span>Lokasi</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'location_asc', 'location_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('created_oldest', 'created_newest')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['created_oldest', 'created_newest'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-calendar"></i>
                                            <span>Tanggal</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'created_oldest', 'created_newest') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">Aksi</th>
                                @elseif($viewMode === 'pallet')
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('pallet_asc', 'pallet_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['pallet_asc', 'pallet_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-layers"></i>
                                            <span>No Pallet</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'pallet_asc', 'pallet_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('location_asc', 'location_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['location_asc', 'location_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-geo-alt"></i>
                                            <span>Lokasi</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'location_asc', 'location_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">
                                        <a href="{{ $sortUrl($sortToggle('total_box_asc', 'total_box_desc')) }}" class="stock-sort-link is-center {{ in_array($sortMode, ['total_box_asc', 'total_box_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-box2"></i>
                                            <span>Total Box</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'total_box_asc', 'total_box_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">
                                        <a href="{{ $sortUrl($sortToggle('total_pcs_asc', 'total_pcs_desc')) }}" class="stock-sort-link is-center {{ in_array($sortMode, ['total_pcs_asc', 'total_pcs_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-stack"></i>
                                            <span>Total PCS</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'total_pcs_asc', 'total_pcs_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">Aksi</th>
                                @else
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('box_number_asc', 'box_number_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['box_number_asc', 'box_number_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-upc-scan"></i>
                                            <span>ID Box</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'box_number_asc', 'box_number_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('part_asc', 'part_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['part_asc', 'part_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-tag"></i>
                                            <span>No Part</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'part_asc', 'part_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('pallet_asc', 'pallet_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['pallet_asc', 'pallet_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-layers"></i>
                                            <span>No Pallet</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'pallet_asc', 'pallet_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">
                                        <a href="{{ $sortUrl($sortToggle('pcs_asc', 'pcs_desc')) }}" class="stock-sort-link is-center {{ in_array($sortMode, ['pcs_asc', 'pcs_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-stack"></i>
                                            <span>PCS</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'pcs_asc', 'pcs_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('location_asc', 'location_desc')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['location_asc', 'location_desc'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-geo-alt"></i>
                                            <span>Lokasi</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'location_asc', 'location_desc') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase;">
                                        <a href="{{ $sortUrl($sortToggle('created_oldest', 'created_newest')) }}" class="stock-sort-link is-left {{ in_array($sortMode, ['created_oldest', 'created_newest'], true) ? 'is-active' : '' }}">
                                            <i class="bi bi-calendar"></i>
                                            <span>Tanggal</span>
                                            <i class="bi {{ $sortIcon($sortMode, 'created_oldest', 'created_newest') }} stock-sort-icon"></i>
                                        </a>
                                    </th>
                                    <th scope="col" style="color: #0C7779; font-weight: 700; padding: 16px 20px; font-size: 13px; text-transform: uppercase; text-align: center;">Aksi</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @if($viewMode === 'part')
                                @foreach($groupedByPart as $partData)
                                    <tr style="border-bottom: 1px solid #e5e7eb; transition: all 0.3s ease;">
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 600;">
                                            <span style="background: linear-gradient(135deg, #f0f4f8 0%, #e0f2fe 100%); color: #0C7779; padding: 8px 14px; border-radius: 10px; font-size: 13px; font-weight: 700; display: inline-block; box-shadow: 0 2px 4px rgba(12, 119, 121, 0.1);">
                                                <span class="stock-identity">{{ $partData['part_number'] }}</span>
                                                @if(($partData['expired_box'] ?? 0) > 0)<span class="badge bg-danger ms-1">{{ $partData['expired_box'] }} box Expired / {{ $partData['expired_pcs'] }} PCS</span>@endif
                                            </span>
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 700; text-align: center; font-size: 15px;">
                                            <span style="background: #f0f4f8; padding: 6px 12px; border-radius: 8px; display: inline-block;">{{ (int) $partData['total_box'] }}</span>
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 700; text-align: center; font-size: 15px;">
                                            <span style="background: #f0f4f8; padding: 6px 12px; border-radius: 8px; display: inline-block;">{{ $partData['total_pcs'] }}</span>
                                        </td>
                                        <td style="padding: 16px 20px; text-align: center;">
                                            <button type="button" class="btn btn-sm js-detail-part"
                                                    aria-label="Detail stok part {{ $partData['part_number'] }}"
                                                    data-part-number="{{ $partData['part_number'] }}"
                                                    data-total-box="{{ $partData['total_box'] }}"
                                                    data-total-pcs="{{ $partData['total_pcs'] }}"
                                                    data-pallet-count="{{ $partData['item_count'] }}"
                                                    style="background: linear-gradient(135deg, #0C7779 0%, #249E94 100%); 
                                                           color: white; 
                                                           border: none; 
                                                           border-radius: 8px;
                                                           padding: 8px 16px;
                                                           font-weight: 600;
                                                           font-size: 13px;
                                                           transition: all 0.3s ease;
                                                           box-shadow: 0 4px 8px rgba(12, 119, 121, 0.15);">
                                                <i class="bi bi-eye"></i> Detail
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            @elseif($viewMode === 'box_id')
                                @php
                                    $canEditBox = auth()->user()->canAccess('stock_edit');
                                    $canDeleteStock = auth()->user()->canAccess('stock_delete');
                                @endphp
                                @foreach($groupedByBoxId as $boxData)
                                    <tr style="border-bottom: 1px solid #e5e7eb; transition: all 0.3s ease;">
                                        @if($canSelectBoxes)
                                            @if(isset($boxData['box_id'], $boxData['box_number']))
                                                @include('shared.partials.stock-bulk-delete-cell', ['number' => $boxData['box_number']])
                                            @else
                                                <td data-bulk-cell hidden></td>
                                            @endif
                                        @endif
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 700;">
                                            <span style="background: linear-gradient(135deg, #f0f4f8 0%, #e0f2fe 100%); color: #0C7779; padding: 8px 14px; border-radius: 10px; font-size: 13px; font-weight: 700; display: inline-block; box-shadow: 0 2px 4px rgba(12, 119, 121, 0.1);">
                                                <span class="stock-identity">{{ $boxData['box_number'] ?? 'Legacy' }}</span>
                                                @if(!empty($boxData['is_expired']))<span class="badge bg-danger ms-1" title="Tidak dapat masuk FIFO sebelum Handle">Expired</span>@endif
                                            </span>
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 600;">
                                            {{ $boxData['part_number'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 600;">
                                            {{ $boxData['pallet_number'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 700; text-align: center; font-size: 15px;">
                                            <span style="background: #f0f4f8; padding: 6px 12px; border-radius: 8px; display: inline-block;">{{ (int) $boxData['pcs_quantity'] }}</span>
                                        </td>
                                        <td style="padding: 16px 20px; color: #4b5563;">
                                            {{ $boxData['location'] ?? 'Unknown' }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #6b7280;">
                                            {{ optional($boxData['created_at'])->format('d M Y H:i') }}
                                        </td>
                                        <td style="padding: 16px 20px; text-align: center;">
                                            <div class="d-inline-flex gap-1 flex-wrap justify-content-center">
                                                @if(!empty($boxData['box_id']))
                                                    <button type="button" class="btn btn-sm btn-outline-primary js-box-history" data-permission="stock_history"
                                                            aria-label="Riwayat box {{ $boxData['box_number'] ?? 'Legacy' }}"
                                                            data-box-id="{{ $boxData['box_id'] ?? '' }}"
                                                            style="font-size: 12px;">
                                                        <i class="bi bi-clock-history"></i> Riwayat
                                                    </button>
                                                    @if($canEditBox && empty($boxData['is_expired']))
                                                        <button type="button" class="btn btn-sm btn-outline-success js-edit-box"
                                                                aria-label="Edit box {{ $boxData['box_number'] ?? 'Legacy' }}"
                                                                data-box-id="{{ $boxData['box_id'] ?? '' }}"
                                                                data-box-number="{{ $boxData['box_number'] ?? '' }}"
                                                                data-part-number="{{ $boxData['part_number'] ?? '' }}"
                                                                data-pcs-quantity="{{ $boxData['pcs_quantity'] ?? 0 }}"
                                                                data-stored-at="{{ optional($boxData['created_at'])->format('Y-m-d H:i') }}"
                                                                style="font-size: 12px;">
                                                            <i class="bi bi-pencil-square"></i> Edit
                                                        </button>
                                                    @endif
                                                    @if($canDeleteStock)
                                                        <button type="button" class="btn btn-sm btn-outline-danger js-delete-box" data-permission="stock_delete_box"
                                                                aria-label="Hapus box {{ $boxData['box_number'] ?? 'Legacy' }} dari stok aktif"
                                                                data-box-id="{{ $boxData['box_id'] ?? '' }}"
                                                                data-box-number="{{ $boxData['box_number'] ?? '' }}"
                                                                data-part-number="{{ $boxData['part_number'] ?? '' }}"
                                                                data-pcs-quantity="{{ $boxData['pcs_quantity'] ?? 0 }}"
                                                                data-pallet-id="{{ $boxData['pallet_id'] ?? '' }}"
                                                                data-pallet-number="{{ $boxData['pallet_number'] ?? '' }}"
                                                                data-location="{{ $boxData['location'] ?? '' }}"
                                                                style="font-size: 12px;">
                                                            <i class="bi bi-trash"></i> Hapus
                                                        </button>
                                                    @endif
                                                @else
                                                    <span class="text-muted small">Legacy</span>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            @elseif($viewMode === 'pallet')
                                @foreach($groupedByPallet as $palletData)
                                    <tr style="border-bottom: 1px solid #e5e7eb; transition: all 0.3s ease;">
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 600;">
                                            <div style="display: flex; align-items: center; gap: 8px;">
                                                <span style="background: #fff8e1; color: #b45309; padding: 6px 12px; border-radius: 8px; font-size: 13px;">
                                                    <span class="stock-identity">{{ $palletData['pallet_number'] }}</span>
                                                @if(($palletData['expired_box'] ?? 0) > 0)<span class="badge bg-danger ms-1">{{ $palletData['expired_box'] }} box Expired / {{ $palletData['expired_pcs'] }} PCS</span>@endif
                                                </span>
                                                @if($palletData['is_merged'])
                                                    <span style="background: #fce7f3; color: #be185d; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700;" title="Pallet hasil merge">
                                                        <i class="bi bi-arrow-repeat"></i> M
                                                    </span>
                                                @endif
                                            </div>
                                        </td>
                                        <td style="padding: 16px 20px; color: #4b5563; font-size: 14px;">
                                            <i class="bi bi-geo-alt me-1"></i> {{ $palletData['location'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 700; text-align: center; font-size: 15px;">
                                            {{ (int) $palletData['total_box'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 700; text-align: center; font-size: 15px;">
                                            {{ $palletData['total_pcs'] }}
                                        </td>
                                        <td style="padding: 16px 20px; text-align: center;">
                                            <button type="button" class="btn btn-sm js-detail-pallet"
                                               aria-label="Lihat isi pallet {{ $palletData['pallet_number'] }}"
                                               data-pallet-id="{{ $palletData['pallet_id'] }}"
                                               style="background: linear-gradient(135deg, #0C7779 0%, #249E94 100%); 
                                                      color: white; 
                                                      border: none; 
                                                      border-radius: 8px;
                                                      padding: 8px 16px;
                                                      font-weight: 600;
                                                      font-size: 13px;
                                                      transition: all 0.3s ease;
                                                      display: inline-block;">
                                                <i class="bi bi-eye"></i> Lihat Isi
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            @else
                                @foreach($notFullBoxes as $box)
                                    <tr style="border-bottom: 1px solid #e5e7eb; transition: all 0.3s ease;">
                                        <td style="padding: 16px 20px; color: #9a3412; font-weight: 700;">
                                            <span style="background: #fff7ed; padding: 6px 12px; border-radius: 8px; display: inline-block;">
                                                <span class="stock-identity">{{ $box['box_number'] }}</span>
                                                @if(!empty($box['is_expired']))<span class="badge bg-danger ms-1" title="Tidak dapat masuk FIFO sebelum Handle">Expired</span>@endif
                                            </span>
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; font-weight: 600;">
                                            {{ $box['part_number'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937;">
                                            {{ $box['pallet_number'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #1f2937; text-align: center; font-weight: 700;">
                                            {{ $box['pcs_quantity'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #4b5563;">
                                            {{ $box['location'] }}
                                        </td>
                                        <td style="padding: 16px 20px; color: #6b7280;">
                                            {{ $box['created_at']?->format('d M Y H:i') }}
                                        </td>
                                        <td style="padding: 16px 20px; text-align: center;">
                                            <div class="d-inline-flex gap-1 flex-wrap justify-content-center">
                                                <button type="button" class="btn btn-sm js-detail-pallet"
                                                   aria-label="Lihat isi pallet {{ $box['pallet_number'] }}"
                                                   data-pallet-id="{{ $box['pallet_id'] }}"
                                                   style="background: linear-gradient(135deg, #0C7779 0%, #249E94 100%); 
                                                          color: white; 
                                                          border: none; 
                                                          border-radius: 8px;
                                                          padding: 8px 12px;
                                                          font-weight: 600;
                                                          font-size: 12px;">
                                                    <i class="bi bi-eye"></i> Detail
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            @endif
                        </tbody>
                    </table>
                </div>
                <p class="stock-scroll-hint">Geser tabel untuk melihat seluruh kolom. Identitas stok tetap terlihat pada layar kecil.</p>
                @if($pages->hasPages())
                    <nav class="stock-pages border-top" aria-label="Halaman hasil stok">
                        <span>{{ number_format($pages->firstItem(), 0, ',', '.') }}–{{ number_format($pages->lastItem(), 0, ',', '.') }}
                            dari {{ number_format($pages->total(), 0, ',', '.') }} hasil</span>
                        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-center">
                            @if($pages->previousPageUrl())
                                <a class="btn btn-outline-primary" rel="prev" href="{{ $pages->previousPageUrl() }}">Sebelumnya</a>
                            @endif
                            <form method="GET" action="{{ route('stock-view.index') }}#stock-results" class="d-flex gap-2 align-items-center">
                                <input type="hidden" name="view_mode" value="{{ $viewMode }}">
                                <input type="hidden" name="sort" value="{{ $sortMode }}">
                                <input type="hidden" name="search" value="{{ $search }}">
                                <label for="stock-page" class="visually-hidden">Nomor halaman</label>
                                <input class="form-control" type="number" id="stock-page" name="page" required
                                       min="1" max="{{ $pages->lastPage() }}" value="{{ $pages->currentPage() }}">
                                <span>dari {{ $pages->lastPage() }}</span>
                                <button class="btn btn-light" type="submit">Buka</button>
                            </form>
                            @if($pages->nextPageUrl())
                                <a class="btn btn-outline-primary" rel="next" href="{{ $pages->nextPageUrl() }}">Berikutnya</a>
                            @endif
                        </div>
                    </nav>
                @endif
            </div>
        @else
            <div class="card border-0 shadow-sm" style="border-radius: 12px;">
                <div class="card-body p-5 text-center">
                    <i class="bi bi-inbox" style="font-size: 3rem; color: #e5e7eb;"></i>
                    <h5 class="mt-4 text-muted" style="font-weight: 600;">
                        @if($search)
                            Tidak ada stok yang cocok dengan "<strong>{{ $search }}</strong>"
                        @else
                            Belum ada stok tersimpan
                        @endif
                    </h5>
                    <p class="text-muted">{{ $search ? 'Coba kata kunci lain atau hapus pencarian untuk melihat stok yang tersedia.' : 'Belum ada stok pada tampilan ini.' }}</p>
                </div>
            </div>
        @endif
    </div>
</div>

@include('shared.stock-view.partials.modals')
@include('shared.stock-view.partials.bootstrap-data')
@endsection

@section('scripts')
@include('shared.stock-view.partials.scripts')
@if($canSelectBoxes)
    <script defer src="{{ asset('js/pages/stock-bulk-delete.js') }}?v={{ filemtime(public_path('js/pages/stock-bulk-delete.js')) }}"></script>
@endif
@endsection
