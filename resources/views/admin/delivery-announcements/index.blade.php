@extends('admin.delivery-announcements.layout')
@section('title', 'Pengumuman Delivery')
@section('announcement-styles')
@include('shared.partials.segmented-navigation-assets')
@endsection
@section('announcement-content')
<header class="plan-header">
    <div><span class="plan-eyebrow">Lokal dan Ekspor</span><h1>Pengumuman Delivery</h1><p>Instruksi untuk customer dan nomor part tertentu. Satu kuota berlaku di kedua lingkup.</p></div>
    <a href="{{ route('delivery-announcements.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Buat pengumuman</a>
</header>
<nav class="segmented-navigation announcement-status-switch" data-view-switch="{{ $showInactive ? 'end' : 'start' }}" data-view-param="status" aria-label="Status pengumuman">
    <span class="segmented-navigation-thumb" aria-hidden="true"></span>
    <a href="{{ route('delivery-announcements.index') }}" data-view-link="start" @if(!$showInactive) aria-current="page" @endif>Aktif</a>
    <a href="{{ route('delivery-announcements.index', ['status' => 'inactive']) }}" data-view-link="end" @if($showInactive) aria-current="page" @endif>Nonaktif</a>
</nav>
<section class="announcement-grid" aria-label="{{ $showInactive ? 'Pengumuman nonaktif' : 'Pengumuman aktif' }}">
    @forelse($announcements as $announcement)
        @php($usage = $announcement->usage())
        <article class="plan-panel">
            <div class="plan-panel-body announcement-card">
                <div class="announcement-card-heading">
                    <div><span class="plan-eyebrow">Part {{ $announcement->part_number }}</span><h2>{{ $announcement->customer_name }}</h2></div>
                    @include('admin.delivery-announcements.badge')
                </div>
                <p class="announcement-preview">{{ $announcement->message }}</p>
                <div class="announcement-card-footer">
                    <span><strong>{{ number_format($usage['remaining'], 0, ',', '.') }}</strong> {{ $announcement->unit }} tersedia</span>
                    <a href="{{ route('delivery-announcements.show', $announcement) }}" class="btn btn-outline-primary" aria-label="Buka pengumuman {{ $announcement->customer_name }} part {{ $announcement->part_number }}">Lihat detail</a>
                </div>
            </div>
        </article>
    @empty
        <div class="plan-panel plan-panel-body plan-empty">
            <strong>{{ $showInactive ? 'Belum ada pengumuman nonaktif' : 'Belum ada pengumuman aktif' }}</strong>
        </div>
    @endforelse
</section>
<div class="mt-3">{{ $announcements->links('pagination::bootstrap-5') }}</div>
@endsection
