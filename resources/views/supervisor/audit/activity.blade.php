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
        <h1>{{ $detail['title'] }}</h1>
        @if($detail['description'])
            <p>{{ $detail['description'] }}</p>
        @endif
    </div>
</header>

<article class="audit-results-panel p-3 p-md-4" aria-label="Rincian kegiatan">
    <dl class="audit-detail-meta">
        <div><dt>Waktu aktivitas</dt><dd>{{ $log->created_at->format('d/m/Y H:i:s') }}</dd></div>
        <div><dt>Petugas</dt><dd>{{ $log->user?->name ?? 'Sistem / pengguna tidak tersedia' }}</dd></div>
    </dl>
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
    @include('supervisor.audit.partials.tables', ['tableHeading' => 'h2'])
    <details aria-labelledby="audit-activity-records">
        <summary id="audit-activity-records">Catatan audit terkait ({{ number_format($entries->count()) }})</summary>
        <ul class="mt-2 mb-0">
            @foreach($entries as $entry)
                <li><strong>#{{ $entry->id }}</strong> {{ $entry->description ?: \App\Support\AuditLogPresenter::actionLabel($entry->action) }}</li>
            @endforeach
        </ul>
    </details>
</article>
@endsection
