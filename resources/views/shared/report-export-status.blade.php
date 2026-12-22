@extends('shared.layouts.app')

@section('title', 'Status ekspor Excel')

@section('content')
<section class="card p-4">
    <h1 class="h3">Ekspor {{ $report->kind === 'audit' ? 'Audit Trail' : 'Laporan Pengiriman' }}</h1>
    <p role="status">{{ match ($report->status) {
        'queued' => 'Laporan sedang menunggu antrean.',
        'running' => 'Laporan sedang disiapkan.',
        'ready' => 'File siap diunduh.',
        default => 'File belum berhasil disiapkan.',
    } }}</p>
    <div class="d-flex gap-2 flex-wrap">
        @if($report->status === 'ready')
            <a data-excel-download class="btn btn-primary" href="{{ route($downloadRoute, $report) }}">Unduh Excel</a>
        @elseif($available)
            <form method="POST" action="{{ route($retryRoute, $report) }}">
                @csrf
                <button class="btn btn-primary" type="submit">Coba lagi</button>
            </form>
        @elseif(in_array($report->status, ['queued', 'running'], true))
            <a class="btn btn-primary" href="{{ request()->url() }}">Perbarui status</a>
        @endif
        <a class="btn btn-outline-secondary" href="{{ route($report->kind === 'audit' ? 'audit.index' : 'reports.withdrawal', $report->filters) }}">Kembali ke laporan</a>
    </div>
</section>
@endsection
