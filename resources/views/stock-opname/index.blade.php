@extends('shared.layouts.app')
@section('title', 'Stock Opname '.$scopeLabel)
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/stock-opname.css') }}?v={{ filemtime(public_path('css/pages/stock-opname.css')) }}">
@endsection
@section('content')
<div class="delivery-plan-page opname-page">
    <header class="plan-header">
        <div><span class="plan-eyebrow">Pemeriksaan gudang · {{ $scopeLabel }}</span><h1>Stock opname {{ $scopeLabel }}</h1><p>Periksa seluruh ID Box, lalu tinjau kesesuaian stok dan history sesi.</p></div>
        <span class="opname-scope"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Lingkup {{ $scopeLabel }}</span>
    </header>
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <section class="plan-panel opname-start" @unless($active) data-opname-stage="{{ $scope }}" @endunless>
        @if($active)
            <div><span class="opname-badge">Sesi aktif</span><h2>{{ $active->code }}</h2><p>Dimulai {{ $active->started_at->format('d/m/Y H:i') }} oleh {{ $active->starter->name }}.</p><p><strong>{{ $activeSummary['found'] }}</strong> box sesuai · {{ $activeSummary['missing'] }} belum terscan · {{ $activeSummary['ng'] }} scan NG.</p></div>
            <a class="btn btn-primary" href="{{ route($base.'.show', $active) }}">{{ $canManage ? 'Lanjutkan scan' : 'Lihat progres' }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        @else
            @php($locked = $announcement && !$announcement->locks_at->isFuture())
            <div data-opname-idle @if($announcement) hidden @endif>
                <h2>Mulai pemeriksaan {{ $scopeLabel }}</h2>
                <p>Semua box yang masih tercatat, termasuk cadangan, reservasi, expired, dan proses QA/packing, menjadi acuan sesi.</p>
                <p>Kirim pengumuman sebelum stok {{ $scopeLabel }} dikunci. Penerimaan, pemindahan, picking, dan pengiriman di lingkup ini berhenti saat hitung mundur selesai.</p>
            </div>
            <div data-opname-waiting @unless($announcement) hidden @endunless>
                <span class="opname-badge" data-opname-stage-status>{{ $locked ? 'Stok terkunci' : 'Pengumuman terkirim' }}</span>
                <h2>{{ 'Stock Opname '.$scopeLabel }}</h2>
                <p data-opname-stage-message>{{ $locked ? 'Sesi opname siap dimulai. Stok dibuka kembali setelah sesi selesai.' : 'Stok akan dikunci saat hitung mundur selesai.' }}</p>
            </div>
            <div data-opname-started hidden>
                <h2>Sesi Stock Opname sudah dimulai</h2>
                <a class="btn btn-outline-primary" href="{{ route($base.'.index') }}">Buka sesi aktif</a>
            </div>
            @if($canStart)
                <button class="btn btn-primary" type="button" data-opname-announce data-bs-toggle="modal" data-bs-target="#opname-announce-modal" @if($announcement) hidden @endif>
                    Jadwalkan Stock Opname
                </button>
                <form method="POST" action="{{ route($base.'.start') }}" id="opname-start-form"
                    @unless($announcement && ($locked || $announcement->announced_by === auth()->id())) hidden @endunless>
                    @csrf
                    <input type="hidden" name="request_token" value="{{ $startToken }}">
                    <input type="hidden" name="announcement_id" value="{{ $announcement?->id }}">
                    <button class="btn btn-primary" type="submit" data-opname-start-button>{{ $locked ? 'Mulai sesi opname' : 'Mulai sekarang' }}</button>
                </form>
            @endif
        @endif
    </section>
    @if(!$active && $canStart)
        <div class="modal" id="opname-announce-modal" tabindex="-1" aria-labelledby="opname-announce-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="POST" action="{{ route($base.'.announce') }}">
                    @csrf
                    <input type="hidden" name="request_token" value="{{ $announcementToken }}">
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="opname-announce-title">Jadwalkan Stock Opname {{ $scopeLabel }}</h2>
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label" for="opname-delay-minutes">Waktu sebelum stok dikunci</label>
                        <div class="input-group">
                            <input class="form-control" id="opname-delay-minutes" name="delay_minutes" type="number" inputmode="numeric"
                                min="1" max="1440" step="1" value="{{ old('delay_minutes') }}" required aria-describedby="opname-announcement-help">
                            <span class="input-group-text" aria-hidden="true">menit</span>
                        </div>
                        <p class="form-text mb-0 mt-2" id="opname-announcement-help">Isi durasi dalam menit. Pengumuman ini dikirim kepada semua pengguna.</p>
                    </div>
                    <div class="modal-footer">
                        <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Batal</button>
                        <button class="btn btn-primary" type="submit">Kirim pengumuman</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
    <section class="plan-panel">
        <div class="plan-panel-heading"><h2>History stock opname {{ $scopeLabel }}</h2><span>{{ $history->total() }} sesi selesai</span></div>
        <div class="plan-table-scroll" tabindex="0" role="region" aria-label="History stock opname {{ $scopeLabel }}">
            <table class="table plan-table mb-0">
                <thead><tr><th>Sesi / operator</th><th>Waktu pemeriksaan</th><th>Box sesuai</th><th>Belum terscan</th><th>Scan NG</th><th></th></tr></thead>
                <tbody>
                @forelse($history as $entry)
                    <tr><th>{{ $entry->code }}<small>{{ $entry->starter->name }}</small></th><td>{{ $entry->started_at->format('d/m/Y H:i') }}<small>Selesai {{ $entry->finished_at->format('d/m/Y H:i') }}</small></td><td>{{ $entry->summary['found'] }}</td><td>{{ $entry->summary['missing'] }}</td><td>{{ $entry->summary['ng'] }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route($base.'.show', $entry) }}">Lihat hasil</a></td></tr>
                @empty<tr><td colspan="6" class="opname-empty">Belum ada sesi opname {{ $scopeLabel }} yang selesai.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @if($history->hasPages())<div class="plan-panel-body">{{ $history->links('pagination::bootstrap-5') }}</div>@endif
    </section>
</div>
@endsection
