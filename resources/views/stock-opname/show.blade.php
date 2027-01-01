@extends('shared.layouts.app')
@section('title', $opname->code.' · Stock Opname '.$scopeLabel)
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/stock-opname.css') }}?v={{ filemtime(public_path('css/pages/stock-opname.css')) }}">
@endsection
@section('content')
@php($canSchedule = auth()->user()->canAccessRoute($base.'.resume-schedule'))
<div class="delivery-plan-page opname-page" data-opname-page data-active="{{ $opname->status === 'active' ? 'true' : 'false' }}" data-detail-url="{{ route($base.'.show', $opname) }}"
    @if($opname->status !== 'completed') data-opname-session="{{ $opname->id }}" data-opname-status="{{ $opname->status }}"
        data-opname-revision="{{ $opname->scan_revision }}" data-opname-resume="{{ $opname->pendingResume?->id }}" @endif>
    <a class="plan-back" href="{{ route($base.'.index') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> History opname {{ $scopeLabel }}</a>
    <header class="plan-header">
        <div><span class="plan-eyebrow">Stock opname {{ $scopeLabel }}</span><h1>{{ $opname->code }}</h1><p>{{ $opname->started_at->format('d/m/Y H:i') }} · {{ $opname->starter->name }}</p></div>
        <div class="plan-inline-actions">
            <span class="opname-scope">{{ $opname->status_label }} · {{ $scopeLabel }}</span>
            @if($opname->status === 'completed')
                <a data-excel-download class="btn btn-outline-primary" href="{{ route($base.'.export', $opname) }}"><i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i> Export Excel</a>
            @endif
        </div>
    </header>
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @if($opname->status === 'completed')
        <p class="alert alert-success">Hasil disimpan {{ $opname->finished_at->format('d/m/Y H:i') }} oleh {{ $opname->finisher->name }}. History memakai kondisi stok saat sesi diselesaikan.</p>
    @endif
    @if($opname->status === 'paused')
        <section class="plan-panel opname-start" aria-labelledby="opname-paused-title">
            <div>
                <h2 id="opname-paused-title">{{ $opname->pendingResume ? 'Stock Opname akan dilanjutkan' : 'Stock Opname dijeda' }}</h2>
                @if($opname->pendingResume)
                    <p>Stok {{ $scopeLabel }} akan dikunci dan scan dibuka kembali pada {{ $opname->pendingResume->locks_at->format('H:i, d/m/Y') }}.</p>
                    <strong data-opname-resume-clock role="timer" aria-live="off" hidden></strong>
                @else
                    <p>Mutasi stok {{ $scopeLabel }} dapat berjalan. Progres di bawah ini berasal dari pemeriksaan sebelum jeda.</p>
                @endif
                <p>Setelah sesi dilanjutkan, scan box baru dan scan ulang box yang berubah.</p>
            </div>
            @if($canSchedule && !$opname->pendingResume)
                <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#opname-announce-modal">Lanjutkan Stock Opname</button>
            @elseif($canSchedule && $opname->pendingResume?->announced_by === auth()->id())
                <form method="POST" id="opname-resume-form" action="{{ route($base.'.resume', $opname) }}">
                    @csrf
                    <input type="hidden" name="announcement_id" value="{{ $opname->pendingResume->id }}">
                    <button class="btn btn-primary" type="submit">Lanjutkan sekarang</button>
                </form>
            @endif
        </section>
        @if($canSchedule && !$opname->pendingResume)
            @include('stock-opname.countdown-modal', [
                'countdownAction' => route($base.'.resume-schedule', $opname),
                'countdownRevision' => $opname->scan_revision,
                'countdownTitle' => 'Lanjutkan Stock Opname '.$scopeLabel,
                'countdownHelp' => 'Pengumuman dikirim kepada semua pengguna. Saat hitung mundur habis, stok dikunci dan scan dibuka kembali.',
            ])
        @endif
    @endif
    <p class="alert alert-warning" data-opname-session-change role="status" hidden></p>
    <div class="opname-summary" aria-label="Ringkasan stock opname">
        @foreach(['baseline'=>'Stok awal', 'found'=>'Box sesuai', 'missing'=>'Belum terscan', 'ng'=>'Scan NG', 'arrivals'=>'Masuk selama sesi', 'departed'=>'Keluar / ID diganti'] as $key => $label)
            <div><span>{{ $label }}</span><strong data-opname-count="{{ $key }}">{{ number_format($summary[$key], 0, ',', '.') }}</strong></div>
        @endforeach
    </div>
    <div class="{{ $opname->status === 'active' && $canManage ? 'opname-workspace' : '' }}">
        @if($opname->status === 'active' && $canManage)
            <section class="plan-panel opname-scan-panel">
                <div class="plan-panel-heading"><h2>Scan ID Box · {{ $scopeLabel }}</h2></div>
                <div class="plan-panel-body">
                    @if(auth()->user()->canAccessRoute($base.'.scan'))
                        <form method="POST" action="{{ route($base.'.scan', $opname) }}" data-opname-scan data-scan-feedback>
                            @csrf
                            <input type="hidden" name="request_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <input type="hidden" name="scan_revision" value="{{ $opname->scan_revision }}">
                            <label class="form-label" for="opname-box">ID Box (8 angka)</label>
                            <div class="opname-scan-field"><input id="opname-box" class="form-control" name="box_number" inputmode="numeric" maxlength="256" autocomplete="off" autofocus required aria-describedby="opname-scan-hint"><button type="submit" class="btn btn-primary"><i class="bi bi-upc-scan" aria-hidden="true"></i> Scan</button></div>
                            <p id="opname-scan-hint" class="plan-help">Tekan Enter atau gunakan scanner. Scan NG tetap dicatat dan Anda dapat melanjutkan box berikutnya.</p>
                        </form>
                        <button type="button" class="btn btn-outline-secondary" data-opname-paste-toggle hidden
                                aria-expanded="false" aria-controls="opname-paste">Tempel Daftar ID</button>
                        <form id="opname-paste" class="opname-paste" data-opname-paste data-scan-feedback
                              data-batch-size="{{ \App\Services\StockOpnameService::SCAN_BATCH_SIZE }}" hidden>
                            <label for="opname-paste-ids" class="form-label">Daftar ID Box</label>
                            <textarea id="opname-paste-ids" class="form-control" name="box_numbers" rows="4" spellcheck="false"
                                      aria-describedby="opname-paste-help opname-paste-error" required></textarea>
                            <p id="opname-paste-help" class="form-text">Tempel kolom ID Box dari Excel atau pisahkan ID dengan koma. Pastikan nol di depan ikut ditempel.</p>
                            <p id="opname-paste-error" class="text-danger small" role="alert" data-opname-paste-error hidden></p>
                            <button type="submit" class="btn btn-primary">Catat Daftar ID</button>
                        </form>
                        <div class="opname-feedback" data-opname-feedback role="status" aria-live="polite">
                            <strong data-opname-outcome>Siap scan</strong><span data-opname-message>Hasil setiap scan akan tersimpan pada sesi ini.</span>
                            <small data-opname-snapshot></small>
                        </div>
                        <p class="opname-queue-status" data-opname-queue role="status">Semua scan sudah tersimpan.</p>
                    @endif
                    <form method="POST" action="{{ route($base.'.refresh', $opname) }}" class="mt-3" data-opname-action>
                        @csrf<button type="submit" class="btn btn-outline-primary w-100">Perbarui perbandingan stok</button>
                    </form>
                    <p class="plan-help mt-2">Perbarui perbandingan untuk memeriksa kembali data stok tanpa membuka kunci.</p>
                    @if($canSchedule)
                        <details class="opname-finish">
                            <summary>Jeda Stock Opname</summary>
                            <form method="POST" action="{{ route($base.'.pause', $opname) }}" data-opname-action>
                                @csrf
                                <input type="hidden" name="scan_revision" value="{{ $opname->scan_revision }}">
                                <input type="hidden" name="confirmed" value="1">
                                <p class="plan-help">Scan akan berhenti untuk semua petugas dan mutasi stok {{ $scopeLabel }} dibuka kembali. Progres tersimpan.</p>
                                <button type="submit" class="btn btn-outline-primary w-100">Jeda sesi</button>
                            </form>
                        </details>
                    @endif
                    <details class="opname-finish">
                        <summary>Selesaikan pemeriksaan</summary>
                        <form method="POST" action="{{ route($base.'.finish', $opname) }}" data-opname-action>
                            @csrf
                            <input type="hidden" name="scan_revision" value="{{ $opname->scan_revision }}">
                            <label class="opname-confirm"><input type="checkbox" name="confirmed" value="1" required><span>Semua operator sudah selesai memindai. Simpan hasil akhir, termasuk box yang belum terscan dan scan NG, lalu buka kembali stok {{ $scopeLabel }}.</span></label>
                            <button type="submit" class="btn btn-primary w-100">Selesaikan sesi &amp; simpan hasil</button>
                        </form>
                    </details>
                </div>
            </section>
        @endif
        <section class="plan-panel">
            <div class="opname-results" data-opname-results>@include('stock-opname.results')</div>
        </section>
    </div>
    <p class="plan-help">Jumlah box dihitung unik. Duplikat dicatat terpisah. Box yang sudah keluar atau berganti ID selama sesi ditampilkan pada perubahan, terpisah dari box belum terscan. Pemeriksaan ID Box mencocokkan keberadaan box, part, PCS, dan lokasi pada rincian mengikuti catatan sistem.</p>
</div>
@endsection
@section('scripts')
<script src="{{ asset('js/scan-feedback.js') }}?v={{ filemtime(public_path('js/scan-feedback.js')) }}"
    data-ok="{{ asset('audio/OK.mp3') }}?v={{ filemtime(public_path('audio/OK.mp3')) }}"
    data-ng="{{ asset('audio/NG.mp3') }}?v={{ filemtime(public_path('audio/NG.mp3')) }}"
    data-duplicate="{{ asset('audio/Duplikat.mp3') }}?v={{ filemtime(public_path('audio/Duplikat.mp3')) }}"></script>
@vite('resources/js/stock-opname.js')
@endsection
