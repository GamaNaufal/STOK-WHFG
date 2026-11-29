@extends('shared.layouts.app')
@php
    $isExport = $isExport ?? false;
    $routePrefix = $routePrefix ?? 'locations';
@endphp

@section('title', 'Kelola Lokasi Penyimpanan')

@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/master-locations.css') }}?v={{ filemtime(public_path('css/pages/master-locations.css')) }}">
@endsection

@section('content')
<div class="location-page">
    <header class="location-page-header">
        <span class="location-page-eyebrow">{{ $isExport ? 'Master data / Ekspor' : 'Master data / Lokal' }}</span>
        <h1>Lokasi penyimpanan{{ $isExport ? " ekspor" : "" }}</h1>
        <p>Kelola kode posisi gudang dan lihat pallet yang sedang menempatinya.</p>
    </header>

<div class="row g-3 location-page-layout">
    <div class="col-lg-4">
        <section class="card border-0 shadow-sm location-form-card" aria-labelledby="location-create-title">
            <div class="location-form-heading">
                <span class="location-form-icon"><i class="bi bi-plus-lg" aria-hidden="true"></i></span>
                <div>
                    <h2 id="location-create-title">Tambah lokasi</h2>
                    <p>Daftarkan satu kode posisi penyimpanan baru.</p>
                </div>
            </div>
            <div class="location-form-body">
                <form action="{{ route($routePrefix.'.store') }}" method="POST">
                    @csrf
                    <div class="location-form-field">
                        <label for="code" class="form-label">Kode lokasi</label>
                        <input type="text" class="form-control @error('code') is-invalid @enderror"
                            id="code" name="code" value="{{ old('code') }}" placeholder="Contoh: A-1-1"
                            maxlength="255" required aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}"
                            aria-describedby="location-create-help @error('code') location-create-error @enderror">
                        <p class="location-form-help" id="location-create-help">Kode disimpan dalam huruf kapital</p>
                        @error('code')
                            <div class="invalid-feedback" id="location-create-error" role="alert">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="location-form-outcome">
                        <i class="bi bi-check-circle" aria-hidden="true"></i>
                        <span>{{ $isExport ? "Lokasi dicatat untuk area penyimpanan ekspor." : "Setelah disimpan, lokasi baru tersedia untuk penempatan pallet." }}</span>
                    </div>
                    <button type="submit" class="btn btn-primary location-form-submit">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i> Tambah lokasi
                    </button>
                </form>
            </div>
        </section>
    </div>

    <div class="col-lg-8">
        <section class="card border-0 shadow-sm location-list" aria-labelledby="location-list-title">
            <div class="location-list-heading">
                <div>
                    <span class="location-list-eyebrow">Master Location</span>
                    <h2 id="location-list-title">Daftar lokasi</h2>
                    <p>Kode lokasi, pemakaian, dan pallet yang menempatinya.</p>
                </div>
                <span class="location-list-count">{{ number_format($locations->total(), 0, ',', '.') }} lokasi</span>
            </div>
            <form action="{{ route($routePrefix.'.index') }}" method="GET" class="location-list-search" role="search" aria-label="Pencarian lokasi penyimpanan">
                <label for="location-search" class="form-label">Cari Kode Lokasi</label>
                <div class="location-list-search-controls">
                    <input type="search" id="location-search" name="q" value="{{ $search }}"
                        class="form-control @error('q') is-invalid @enderror" placeholder="Contoh A-1" maxlength="255"
                        @error('q') aria-invalid="true" aria-describedby="location-search-error" @enderror>
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="bi bi-search" aria-hidden="true"></i> Cari
                    </button>
                    @if($search !== '')
                        <a class="btn btn-outline-secondary" href="{{ route($routePrefix.'.index') }}">Reset Pencarian</a>
                    @endif
                </div>
                @error('q')
                    <p id="location-search-error" class="invalid-feedback d-block" role="alert">{{ $message }}</p>
                @enderror
            </form>
            @if($locations->isNotEmpty())
            <div class="table-responsive location-list-scroll" tabindex="0" role="region" aria-label="Daftar lokasi penyimpanan, geser untuk melihat seluruh kolom">
                <table class="table table-hover align-middle location-list-table">
                    <thead>
                        <tr>
                            <th scope="col">Kode lokasi</th>
                            <th scope="col">Kondisi</th>
                            <th scope="col">Pallet aktif</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($locations as $location)
                            @php
                                $isOccupied = (bool) $location->is_occupied;
                                $isReserved = $isExport && $location->reservation;
                                $hasPlanning = $isExport && $location->planned_pallets_exists;
                                $hasExportStock = $isExport && $location->stock_pallet_history_exists;
                                $deletionBlocked = ($isOccupied && $location->current_pallet_id) || $hasPlanning || $hasExportStock;
                            @endphp
                            <tr>
                                <th scope="row" class="location-list-code">{{ $location->code }}</th>
                                <td>
                                    <span class="location-list-status {{ $isOccupied || $isReserved ? 'is-occupied' : 'is-available' }}">
                                        <span class="location-list-status-dot" aria-hidden="true"></span>
                                        {{ $isReserved ? 'Direservasi' : ($isOccupied ? 'Terisi' : 'Kosong') }}
                                    </span>
                                </td>
                                <td class="location-list-pallet">
                                    @if($isExport && $location->stockPallet)
                                        {{ $location->stockPallet->number }} · {{ $location->stockPallet->location_code }}
                                    @elseif($isReserved)
                                        Pallet {{ $location->reservation->pallet->position }} · {{ $location->reservation->palletPlan->deliveryPlan?->plan_code ?? 'Rencana delivery' }}
                                    @elseif($location->currentPallet)
                                        {{ $location->currentPallet->pallet_number }}
                                    @elseif($isOccupied)
                                        <span class="location-list-muted">Data pallet tidak tersedia</span>
                                    @else
                                        <span class="location-list-muted">Belum ditempati</span>
                                    @endif
                                </td>
                                <td>
                                    <div>
                                        <div class="location-list-actions">
                                            <a href="{{ route($routePrefix.'.edit', $location->id) }}" class="btn btn-sm btn-outline-primary" aria-label="Edit lokasi {{ $location->code }}">
                                                <i class="bi bi-pencil" aria-hidden="true"></i> Edit
                                            </a>
                                            <button type="button" class="btn btn-sm btn-outline-danger js-delete-location"
                                                aria-label="Hapus lokasi {{ $location->code }}"
                                                data-delete-url="{{ route($routePrefix.'.destroy', $location->id) }}"
                                                data-location-code="{{ $location->code }}"
                                                @if($deletionBlocked) disabled @endif>
                                                <i class="bi bi-trash" aria-hidden="true"></i> Hapus
                                            </button>
                                        </div>
                                        @if($hasExportStock)
                                            <small class="location-list-action-note">Lokasi tercatat pada histori stok ekspor.</small>
                                        @elseif($hasPlanning)
                                            <small class="location-list-action-note">Lokasi tercatat pada perencanaan pallet.</small>
                                        @elseif($deletionBlocked)
                                            <small class="location-list-action-note">Pindahkan pallet sebelum mengubah atau menghapus.</small>
                                        @elseif($isOccupied)
                                            <small class="location-list-action-note">Periksa data pallet lokasi ini sebelum mengubah.</small>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
                <div class="location-list-footer">
                    <p>Menampilkan {{ $locations->firstItem() }}–{{ $locations->lastItem() }} dari {{ $locations->total() }} lokasi</p>
                    @if($locations->hasPages())
                        {{ $locations->onEachSide(1)->links('pagination::bootstrap-5') }}
                    @endif
                </div>
            @else
                <div class="location-list-empty">
                    @if($locations->total() > 0)
                        <strong>Halaman Ini Kosong</strong>
                        <a href="{{ $locations->url(1) }}">Kembali ke halaman pertama</a>
                    @elseif($search !== '')
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <strong>Lokasi Tidak Ditemukan</strong>
                        <span>Coba masukkan bagian lain dari kode lokasi.</span>
                    @else
                        <i class="bi bi-geo-alt" aria-hidden="true"></i>
                        <strong>Belum Ada Lokasi</strong>
                        <span>Tambahkan kode lokasi melalui formulir Tambah Lokasi.</span>
                    @endif
                </div>
            @endif
        </section>
    </div>
</div>
</div>

@endsection

@push('scripts')
@if(!request()->has('q') && !$errors->has('q'))
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const codeInput = document.getElementById('code');
        if (codeInput && window.matchMedia('(min-width: 992px) and (pointer: fine)').matches) {
            codeInput.focus();
        }
    });
</script>
@endif
@endpush

@section('scripts')
<script>
    (function () {
        const buttons = document.querySelectorAll('.js-delete-location');
        buttons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const deleteUrl = btn.getAttribute('data-delete-url') || '#';
                const code = btn.getAttribute('data-location-code') || '-';
                const safeCode = code.replace(/[&<>"']/g, (character) => ({
                    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
                })[character]);

                WarehouseAlert.delete({
                    title: 'Hapus Lokasi?',
                    itemName: `lokasi ${safeCode}`,
                    warningItems: [
                        'Kode ini tidak lagi tersedia untuk penempatan pallet baru.',
                        'Tindakan ini <strong>tidak dapat dibatalkan</strong>.'
                    ],
                    confirmText: 'Ya, Hapus',
                    onConfirm: () => {
                        const form = document.createElement('form');
                        form.method = 'POST';
                        form.action = deleteUrl;
                        form.innerHTML = `
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <input type="hidden" name="_method" value="DELETE">
                        `;
                        document.body.appendChild(form);
                        form.submit();
                    }
                });
            });
        });
    })();
</script>
@endsection
