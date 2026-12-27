@extends('shared.layouts.app')

@section('title', 'Laporan Audit Trail - Warehouse FG Yamato')

@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/audit-trail.css') }}?v={{ filemtime(public_path('css/pages/audit-trail.css')) }}">
<style>
    .audit-description {
        color: #334155;
        font-size: 0.875rem;
        line-height: 1.65;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }
</style>
@endsection

@section('content')
<header class="audit-page-header">
    <div class="audit-page-intro">
        <span class="audit-page-eyebrow">Laporan operasional</span>
        <h1>Laporan Audit Trail</h1>
        <p>Telusuri aktivitas stok, pallet, dan delivery beserta rincian yang tercatat saat aksi terjadi.</p>
    </div>
    <div class="audit-page-export">
        @if(auth()->user()->canAccess('audit_download') && app(\App\Services\ReportExports::class)->available())
            <form method="POST" action="{{ route('audit.jobs.start.export', array_filter($filters, fn ($value) => filled($value))) }}">
                @csrf
                <button type="submit" class="btn btn-outline-primary">Siapkan Excel di latar belakang</button>
            </form>
        @endif
        <span>Excel mengikuti filter dan merinci catatan per box jika tersedia.</span>
        <a data-excel-download href="{{ route('audit.export', array_filter($filters, fn ($value) => filled($value))) }}" class="btn btn-outline-primary">
            <i class="bi bi-download" aria-hidden="true"></i> Export Excel
        </a>
    </div>
</header>

<section class="audit-overview" aria-labelledby="audit-overview-title">
    <div class="audit-overview-heading">
        <div>
            <h2 id="audit-overview-title">Ringkasan aktivitas</h2>
            <p>Jumlah kegiatan sesuai pencarian dan filter. Pengembalian dihitung terpisah dari stok keluar.</p>
        </div>
        <span class="audit-overview-period">
            @if($filters['start_date'] || $filters['end_date'])
                {{ $filters['start_date'] ?: 'Awal data' }} – {{ $filters['end_date'] ?: 'Sekarang' }}
            @else
                Semua tanggal
            @endif
        </span>
    </div>
    @include('shared.partials.report-support', [
        'content' => $summary === null ? null : 'supervisor.audit.summary',
        'autoLoad' => true,
        'placeholderView' => 'supervisor.audit.summary-placeholder',
        'supportUrl' => route('audit.support', ['component' => 'summary'] + array_filter($filters, fn ($value) => filled($value))),
        'fallbackUrl' => request()->fullUrlWithQuery(['with_support' => 1]).'#audit-overview-title',
        'label' => 'Muat ringkasan aktivitas',
    ])
</section>

<!-- Filter Form -->
@php
    $processes = \App\Support\AuditCatalog::PROCESSES;
    $events = \App\Support\AuditCatalog::options();
    $scopes = \App\Support\AuditCatalog::SCOPES;
    $query = array_filter(request()->only(array_keys($filters)), fn ($v) => is_scalar($v) && filled($v));
    $activeFilterCount = count($query);
    $context = Arr::only($query, ['q', 'start_date', 'end_date', 'scope', 'user_id']);
    $shortcuts = [
        ['withdrawal', 'out', 'Stok keluar'], ['withdrawal', 'return', 'Pengembalian'],
        ['correction', 'edit', 'Koreksi box'], ['correction', 'delete_box', 'Hapus box'],
        ['correction', 'delete_pallet', 'Hapus pallet'], ['picking', 'issue', 'Kendala scan'],
    ];
@endphp
<section class="card audit-filter-panel mb-4" aria-labelledby="audit-filter-title">
    <header class="audit-panel-heading">
        <div>
            <h2 id="audit-filter-title">Filter aktivitas</h2>
        </div>
        <span class="audit-filter-count">{{ $activeFilterCount }} filter aktif</span>
    </header>
    <div class="card-body">
        <form method="GET" action="{{ route('audit.index') }}" class="audit-filter-form">
            <div class="audit-filter-field audit-search-field">
                <label for="audit-search" class="form-label">Cari di Audit Trail</label>
                <input id="audit-search" type="search" class="form-control" name="q" value="{{ $filters['q'] }}"
                       maxlength="160" placeholder="ID Box, nomor part, pallet, atau lokasi"
                       aria-describedby="audit-search-hint" enterkeyhint="search">
            </div>
            <div class="audit-filter-field">
                <label for="audit-start-date" class="form-label">Dari tanggal</label>
                <input id="audit-start-date" type="date" class="form-control" name="start_date" value="{{ $filters['start_date'] ?? '' }}">
            </div>
            <div class="audit-filter-field">
                <label for="audit-end-date" class="form-label">Sampai tanggal</label>
                <input id="audit-end-date" type="date" class="form-control" name="end_date" value="{{ $filters['end_date'] ?? '' }}">
            </div>
            <div class="audit-filter-field">
                <label for="audit-scope" class="form-label">Lingkup</label>
                <select id="audit-scope" class="form-select" name="scope">
                    <option value="">Semua lingkup</option>
                    @foreach($scopes as $key => $label)
                        <option value="{{ $key }}" @selected($filters['scope'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="audit-filter-field">
                <label for="audit-process" class="form-label">Proses</label>
                <select id="audit-process" class="form-select" name="process">
                    <option value="">Semua proses</option>
                    @foreach($processes as $key => $label)
                        <option value="{{ $key }}" @selected($filters['process'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="audit-filter-field">
                <label for="audit-event" class="form-label">Aksi</label>
                <select id="audit-event" class="form-select" name="event" data-events="{{ json_encode($events) }}" @disabled(!$filters['process'])>
                    <option value="">{{ $filters['process'] ? 'Semua aksi' : 'Pilih proses dahulu' }}</option>
                    @foreach($events[$filters['process']] ?? [] as $key => $label)
                        <option value="{{ $key }}" @selected($filters['event'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <noscript>Pilih proses dan tekan Cari untuk memuat pilihan aksi.</noscript>
            </div>
            <div class="audit-filter-field">
                <label for="audit-user" class="form-label">Petugas</label>
                @include('shared.partials.report-operators', ['id' => 'audit-user', 'placeholder' => 'Semua petugas'])
                @if($summary === null)
                    @include('shared.partials.report-support', [
                        'target' => 'audit-user',
                        'supportUrl' => route('audit.support', ['component' => 'operators'] + array_filter(Arr::only($filters, ['user_id']))),
                        'fallbackUrl' => request()->fullUrlWithQuery(['with_support' => 1]).'#audit-user',
                        'label' => 'Muat pilihan petugas',
                        'loadOnOpen' => true,
                    ])
                @endif
            </div>
            @foreach(Arr::only($query, ['type', 'action', 'quick_filter']) as $key => $value)
                <input type="hidden" data-legacy-filter name="{{ $key }}" value="{{ $value }}">
            @endforeach
            <div class="audit-filter-actions">
                <button type="submit" class="btn btn-primary"><i class="bi bi-search" aria-hidden="true"></i> Cari</button>
                <a href="{{ route('audit.index') }}" class="btn btn-outline-secondary">Atur ulang</a>
            </div>
        </form>
        <p id="audit-search-hint" class="audit-search-hint">Pencarian juga mencakup nomor delivery, referensi batch, customer, dan petugas.</p>
        <div class="audit-quick-filters" aria-label="Filter cepat">
            <span>Filter cepat</span>
            @foreach($shortcuts as [$process, $event, $label])
                @php
                    $active = ($filters['process'] === $process && $filters['event'] === $event) || ($event === 'edit' && $filters['quick_filter'] === 'box_edit');
                @endphp
                <a href="{{ route('audit.index', $context + ($active ? [] : compact('process', 'event'))) }}"
                   class="audit-quick-link {{ $active ? 'is-active' : '' }}" @if($active) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </div>
        @if($activeFilterCount)
            <div class="audit-applied" aria-label="Filter yang diterapkan">
                @foreach($query as $field => $value)
                    @php
                        $label = match ($field) {
                            'q' => 'Cari “'.$value.'”', 'start_date' => 'Dari '.$value, 'end_date' => 'Sampai '.$value,
                            'scope' => $scopes[$value] ?? $value, 'process' => $processes[$value] ?? $value,
                            'event' => $events[$filters['process']][$value] ?? $value,
                            'user_id' => $value === 'system' ? 'Sistem / petugas tidak tercatat' : ($users->firstWhere('id', $value)?->name ?? 'Petugas #'.$value),
                            'type' => \App\Support\AuditLogPresenter::typeLabel($value),
                            'action' => \App\Support\AuditLogPresenter::actionLabel($value),
                            default => $value === 'box_edit' ? 'Perubahan box' : 'Penghapusan stok',
                        };
                    @endphp
                    <a href="{{ route('audit.index', Arr::except($query, $field === 'process' ? ['process','event'] : [$field])) }}"
                       aria-label="Lepas filter {{ $label }}">{{ $label }} <span aria-hidden="true">×</span></a>
                @endforeach
            </div>
        @endif
    </div>
</section>

<!-- Audit Trail Table -->
<section class="card audit-results-panel" aria-labelledby="audit-results-title">
    <header class="audit-panel-heading">
        <div>
            <h2 id="audit-results-title">Riwayat aktivitas</h2>
            <p>Aktivitas terbaru ditampilkan lebih dahulu. Rincian memuat catatan yang tersimpan saat aksi terjadi.</p>
        </div>
        <span class="audit-results-count">{{ number_format($auditLogs->total()) }} aktivitas sesuai filter</span>
    </header>
    <div class="card-body p-0">
        @if($auditLogs->count() > 0)
            <p class="audit-scroll-hint" id="audit-scroll-hint">Geser tabel untuk melihat semua kolom. Nomor baris tetap terlihat.</p>
            <div class="table-responsive audit-results-scroll" tabindex="0" role="region" aria-labelledby="audit-results-title" aria-describedby="audit-scroll-hint">
                <table class="table table-hover mb-0 audit-table">
                    <caption class="visually-hidden">Riwayat audit sesuai filter, diurutkan dari aktivitas terbaru</caption>
                    <thead>
                        <tr>
                            <th scope="col">No</th>
                            <th scope="col">Tanggal & waktu</th>
                            <th scope="col">Lingkup / proses</th>
                            <th scope="col">Aktivitas dan dampak</th>
                            <th scope="col">Petugas</th>
                            <th scope="col">Rincian</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($auditLogs as $key => $log)
                            @php
                                $activityLabel = \App\Support\AuditLogPresenter::headline($log);
                                $preview = \App\Support\AuditLogPresenter::preview($log);
                            @endphp
                            @php($date = $log->created_at)
                            <tr>
                                <th scope="row" class="audit-row-number">{{ $auditLogs->firstItem() + $key }}</th>
                                <td>
                                    @if($date)
                                        <time class="audit-row-date" datetime="{{ $date->toIso8601String() }}">
                                            <strong>{{ $date->format('d/m/Y') }}</strong>
                                            <span>{{ $date->format('H:i:s') }}</span>
                                        </time>
                                    @else
                                        <span>Tidak tercatat</span>
                                    @endif
                                </td>
                                <td>
                                    <span class="audit-scope">{{ $scopes[\App\Support\AuditCatalog::scope($log)] }}</span>
                                    <div>{{ $processes[\App\Support\AuditCatalog::process($log)] ?? 'Riwayat lainnya' }}</div>
                                </td>
                                <td class="audit-description-cell">
                                    <strong class="audit-row-action">{{ $activityLabel }}</strong>
                                    @if($preview)<div class="audit-preview">{{ $preview }}</div>@endif
                                    @if($log->description && (!$preview || $log->activity_member_count === 1))
                                        <div class="audit-description">{{ $log->description }}</div>
                                    @endif
                                </td>
                                <td><span class="audit-row-operator">{{ $log->user?->name ?? 'Sistem / tidak tercatat' }}</span></td>
                                <td>
                                    <a class="btn btn-outline-primary audit-detail-trigger"
                                       href="{{ route('audit.show', ['log' => $log] + request()->query()) }}"
                                       aria-label="Lihat rincian {{ $activityLabel }} nomor {{ $auditLogs->firstItem() + $key }}">Lihat rincian</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="audit-results-pagination">
                <p>Menampilkan {{ number_format($auditLogs->firstItem() ?? 0) }}–{{ number_format($auditLogs->lastItem() ?? 0) }} dari {{ number_format($auditLogs->total()) }} aktivitas</p>
                {{ $auditLogs->appends(request()->query())->fragment('audit-results-title')->links('pagination::bootstrap-5') }}
            </div>
        @else
            <div class="audit-results-empty">
                <x-empty-state 
                    icon="bi-file-earmark-text"
                    title="{{ $activeFilterCount ? 'Tidak ada aktivitas sesuai filter' : 'Belum ada data audit' }}"
                    message="{{ $activeFilterCount ? 'Coba kata kunci lain atau ubah filter yang dipilih.' : 'Aktivitas sistem akan muncul di sini setelah tercatat.' }}"
                />
            </div>
        @endif
    </div>
</section>

@endsection

@section('scripts')
<script type="module" src="{{ asset('js/pages/audit-trail.js') }}?v={{ filemtime(public_path('js/pages/audit-trail.js')) }}"></script>
<script type="module" src="{{ asset('js/report-support.js') }}?v={{ filemtime(public_path('js/report-support.js')) }}"></script>
@endsection
