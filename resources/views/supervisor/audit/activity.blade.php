@extends('shared.layouts.app')

@section('title', $detail['title'].' - Audit Trail')

@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/audit-trail.css') }}?v={{ filemtime(public_path('css/pages/audit-trail.css')) }}">
@endsection

@section('content')
<header class="audit-page-header">
    <div class="audit-page-intro">
        <a href="{{ route('audit.index', $filters) }}#audit-results-title" class="btn btn-outline-primary mb-3">
            <i class="bi bi-arrow-left" aria-hidden="true"></i> Kembali ke Audit Trail
        </a>
        <h1>{{ \App\Support\AuditLogPresenter::headline($log) }}</h1>
        @if($detail['description'])
            @if($log->action === 'box_updated_by_admin_warehouse')
                <h2 class="h6 mt-3">Alasan perubahan</h2>
            @endif
            <p>{{ $detail['description'] }}</p>
        @endif
    </div>
</header>

<article class="audit-results-panel p-3 p-md-4" aria-label="Rincian kegiatan">
    <dl class="audit-detail-meta">
        <div><dt>Audit</dt><dd>#{{ $log->id }} · {{ \App\Support\AuditLogPresenter::typeLabel($log->type) }}</dd></div>
        <div><dt>Lingkup dan proses</dt><dd>{{ \App\Support\AuditCatalog::SCOPES[\App\Support\AuditCatalog::scope($log)] }} · {{ \App\Support\AuditCatalog::PROCESSES[\App\Support\AuditCatalog::process($log)] ?? 'Riwayat lainnya' }}</dd></div>
        <div><dt>Waktu aktivitas</dt><dd>{{ $log->created_at?->format('d/m/Y H:i:s') ?? 'Tidak tercatat' }}</dd></div>
        <div><dt>Petugas</dt><dd>{{ $log->user?->name ?? 'Sistem / pengguna tidak tersedia' }}</dd></div>
    </dl>
    @if($review)
        <section class="audit-detail-summary {{ $review['tone'] }}" aria-label="Pemeriksaan FIFO">
            <strong>{{ $review['status'] }}</strong>
            @if(!empty($detail['insight']))<p>{{ $detail['insight'] }}</p>@endif
            <p>{{ $review['message'] }}</p>
        </section>
        @include('supervisor.audit.partials.tables', ['tableHeading' => 'h2'])
    @elseif(!empty($detail['insight']))
        <div class="audit-detail-summary"><strong>{{ $detail['insight'] }}</strong></div>
    @endif
    @if($detail['changes'])
        <section class="audit-detail-section" aria-labelledby="audit-activity-changes">
            <div class="audit-detail-section-heading"><h2 id="audit-activity-changes">Data yang berubah</h2><span>{{ count($detail['changes']) }} perubahan</span></div>
            <div class="audit-change-heading" aria-hidden="true"><span>Informasi</span><span>Sebelum</span><span>Sesudah</span></div>
            @foreach($detail['changes'] as $change)
                <div class="audit-change-row">
                    <strong>{{ $change['label'] }}</strong>
                    <div><span class="audit-value-label">Sebelum: </span>{{ $change['before'] }}</div>
                    <div class="audit-value-after"><span class="audit-value-label">Sesudah: </span>{{ $change['after'] }}</div>
                </div>
            @endforeach
        </section>
    @endif
    @if($detail['facts'])
        <section class="audit-detail-section" aria-labelledby="audit-activity-facts">
            <div class="audit-detail-section-heading"><h2 id="audit-activity-facts">Informasi terkait</h2></div>
            <dl class="audit-facts">
                @foreach($detail['facts'] as $fact)
                    <div><dt>{{ $fact['label'] }}</dt><dd>{{ $fact['value'] }}</dd></div>
                @endforeach
            </dl>
        </section>
    @endif
    @unless($review)
        @include('supervisor.audit.partials.tables', ['tableHeading' => 'h2'])
    @endunless
    @if(!empty($opnameUrl))
        <a class="btn btn-outline-primary" href="{{ $opnameUrl }}">Lihat hasil scan Stock Opname</a>
    @endif
    @if(!$detail['changes'] && !$detail['facts'] && !$detail['tables'])
        <p class="audit-detail-empty">Aktivitas ini hanya memiliki catatan ringkas. Rincian barang atau perubahan tidak tercatat.</p>
    @endif
    @if($related->isNotEmpty())
        <section class="audit-related audit-detail-section">
            <div class="audit-detail-section-heading"><h2>Kegiatan terhubung</h2></div>
            <ul>
                @foreach($related as $entry)
                    <li>
                        <a href="{{ route('audit.show', ['log' => $entry] + $filters) }}">#{{ $entry->id }} · {{ \App\Support\AuditLogPresenter::headline($entry) }}</a>
                        · {{ $entry->created_at?->format('d/m/Y H:i:s') ?? 'Waktu tidak tercatat' }} · {{ $entry->user?->name ?? 'Sistem / tidak tercatat' }}
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    <details class="audit-related" aria-labelledby="audit-activity-records">
        <summary id="audit-activity-records">Catatan audit terkait ({{ number_format($entries->count()) }})</summary>
        <ul class="mt-2 mb-0">
            @foreach($entries as $entry)
                <li><strong>#{{ $entry->id }}</strong> · {{ $entry->created_at?->format('d/m/Y H:i:s') ?? 'Waktu tidak tercatat' }} · {{ $entry->user?->name ?? 'Sistem / tidak tercatat' }}<br>{{ $entry->description ?: \App\Support\AuditLogPresenter::actionLabel($entry->action) }}</li>
            @endforeach
        </ul>
    </details>
</article>
@endsection
