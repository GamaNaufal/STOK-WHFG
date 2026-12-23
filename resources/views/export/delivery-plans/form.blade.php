@extends('shared.layouts.app')
@section('title', $plan ? 'Ubah Rencana Delivery Ekspor' : 'Rencana Delivery Ekspor Baru')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
@endsection

@section('content')
@php
    $initialRows = old('items', $rows) ?: [['part_number' => '', 'pcs_quantity' => '']];
    $initialSource = old('source_type', $plan?->source_type ?? 'manual');
    $stockSource = $plan?->automaticStockSource();
    $selectedCustomerId = old('customer_id', $customerId);
    $usesCustomerStock = in_array($stockSource, [\App\Models\ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER, \App\Models\ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL], true);
@endphp
<div class="delivery-plan-page" id="delivery-plan-editor" data-import-url="{{ route('export.delivery-plans.import-excel') }}" @if($customerReady) data-customer-match-url="{{ route('export.customers.options') }}" @endif>
    <header class="plan-header">
        <div>
            <a class="plan-back" href="{{ route('export.delivery-plans.index') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Rencana delivery</a>
            <span class="plan-eyebrow">Pengiriman ekspor</span>
            <h1>{{ $plan ? 'Ubah rencana delivery' : 'Rencana delivery baru' }}</h1>
            <p>Isi kode part dari dokumen atau label. Pemetaan dan kapasitas box mengikuti master part bersama.</p>
        </div>
    </header>
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            <strong>Periksa kembali rencana sebelum menyimpan.</strong>
            <ul class="mb-0 mt-2">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    @if($plan?->pendingRevision)
        @include('export.delivery-plans.revision-banner', ['delivery' => $plan])
    @endif
    <section class="plan-panel" aria-labelledby="plan-import-title">
        <div class="plan-panel-heading"><div><h2 id="plan-import-title"><span class="ui-step" aria-hidden="true">01</span> Mulai dari input atau dokumen</h2><p>Satu dokumen untuk satu customer. Hasil pembacaan dapat dikoreksi sebelum disimpan.</p></div></div>
        <div class="plan-panel-body">
            <div class="plan-input-methods" aria-label="Cara mengisi rencana">
                <button type="button" class="btn btn-outline-secondary is-selected" data-input-mode="manual" aria-pressed="true">Isi manual</button>
                <button type="button" class="btn btn-outline-secondary" data-input-mode="excel" data-permission="export_delivery_import" aria-pressed="false"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Dari Excel</button>
            </div>
            <div id="plan-excel-panel" class="plan-import-panel" hidden>
                <label class="form-label" for="plan-excel-file">File Excel</label>
                <input class="form-control" type="file" id="plan-excel-file" accept=".xlsx,.xls" aria-describedby="excel-help">
                <p class="plan-help" id="excel-help">Format .xlsx atau .xls, maksimal 5 MB dan 500 baris part. Gunakan satu sheet untuk satu customer.</p>
                <div class="plan-inline-actions">
                    <button type="button" class="btn btn-primary" id="plan-read-excel">Baca Excel</button>
                    <a data-excel-download class="btn btn-outline-secondary" href="{{ route('export.delivery-plans.template') }}"><i class="bi bi-download" aria-hidden="true"></i> Unduh template Excel</a>
                </div>
            </div>
            <p id="plan-import-status" class="plan-import-status" role="status" aria-live="polite"><i class="bi bi-check-circle-fill" data-import-icon aria-hidden="true" hidden></i><span data-import-message></span></p>
            <div id="plan-import-warnings" class="alert alert-warning mt-3 mb-0" role="status" aria-live="polite" hidden>
                <strong>Periksa hasil impor</strong><ul id="plan-warning-list" class="mb-0 mt-2"></ul>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="plan-undo-import" hidden>Batalkan hasil impor</button>
        </div>
    </section>

    <form method="POST" action="{{ $plan ? route('export.delivery-plans.update', $plan) : route('export.delivery-plans.store') }}" id="delivery-plan-form">
        @csrf
        <input type="hidden" name="request_token" value="{{ old('request_token', (string)\Illuminate\Support\Str::uuid()) }}">
        @if($plan) @method('PUT') @endif
        <input type="hidden" name="revision" value="{{ old('revision', $plan?->revision ?? 1) }}">
        @if($plan?->pendingRevision)<input type="hidden" name="pending_revision_id" value="{{ $plan->pendingRevision->id }}">@endif
        <input type="hidden" name="source_type" id="plan-source-type" value="{{ $initialSource }}">
        <input type="hidden" name="source_name" id="plan-source-name" value="{{ old('source_name', $plan?->source_name) }}">
        <section class="plan-panel" aria-labelledby="plan-customer-title">
            <div class="plan-panel-heading"><div><h2 id="plan-customer-title"><span class="ui-step" aria-hidden="true">02</span> Tujuan pengiriman</h2><p>Lengkapi kode rencana, customer dan batas tanggal pengiriman.</p></div></div>
            <div class="plan-panel-body plan-fields">
                <div><label class="form-label" for="plan-code">Kode rencana delivery</label>
                    <input type="text" class="form-control" name="plan_code" id="plan-code" required maxlength="100" value="{{ old('plan_code', $plan?->plan_code) }}" placeholder="Contoh: RDYR0925" autocomplete="off" aria-describedby="plan-code-help">
                    <p class="plan-help" id="plan-code-help">Wajib diisi dan unik sepanjang histori. Huruf besar/kecil dan spasi awal/akhir dianggap sama. Kode dari dokumen dapat dikoreksi sebelum disimpan.</p>
                </div>
                <div><label class="form-label" for="plan-customer">Nama customer</label>
                    <input type="text" class="form-control" name="customer_name" id="plan-customer" maxlength="255" value="{{ old('customer_name', $plan?->customer_name) }}" required autocomplete="off" @if($customerReady) list="plan-customer-options" aria-describedby="plan-customer-match" @endif>
                    @if($customerReady)
                        <datalist id="plan-customer-options">@foreach($masterCustomers as $mc)<option value="{{ $mc->name }}">{{ $mc->code }}{{ $mc->is_active ? '' : ', riwayat nonaktif' }}</option>@endforeach</datalist>
                        <input type="hidden" name="customer_reference_version" value="1">
                        <input type="hidden" name="general_customer_name" id="plan-general-customer-name">
                        <input type="hidden" name="customer_id" id="plan-customer-id" value="{{ old('customer_id', $customerId) }}" data-required="{{ !$plan || $customerId ? '1' : '0' }}" data-legacy-name="{{ $plan && !$customerId ? $plan->customer_name : '' }}">
                        <input type="hidden" name="customer_source_name" id="plan-customer-source" value="{{ old('customer_source_name', $plan?->customerLink?->source_name) }}">
                        <p class="plan-help" id="plan-customer-match" role="status" aria-live="polite">Pilih customer master atau masukkan nama customer Umum.</p>
                    @endif
                </div>
                <div><label class="form-label" for="plan-deadline">Batas tanggal pengiriman</label>
                    <input type="date" class="form-control" name="delivery_deadline" id="plan-deadline" value="{{ old('delivery_deadline', $plan?->delivery_deadline?->format('Y-m-d')) }}" required>
                </div>
                @if($customerReady)
                    <fieldset aria-describedby="plan-stock-source-help">
                        <legend class="form-label float-none mb-1">Sumber stok untuk reservasi otomatis</legend>
                        <input type="hidden" name="reserve_customer_stock" value="0">
                        <input type="hidden" name="reserve_general_stock" value="0">
                        <div class="plan-stock-choices">
                            <label class="plan-stock-choice" for="plan-reserve-customer">
                                <input type="checkbox" class="form-check-input" id="plan-reserve-customer" name="reserve_customer_stock" value="1" @disabled(!$selectedCustomerId)
                                    @checked(old('reserve_customer_stock', $usesCustomerStock))>
                                <span class="form-check-label">Box Customer</span>
                            </label>
                            <label class="plan-stock-choice" for="plan-reserve-general">
                                <input type="checkbox" class="form-check-input" id="plan-reserve-general" name="reserve_general_stock" value="1"
                                    @checked(old('reserve_general_stock', $plan?->allowsAutomaticGeneralStock()))>
                                <span class="form-check-label">Box Umum</span>
                            </label>
                        </div>
                        <p class="plan-help" id="plan-stock-source-help" role="status">Kosongkan keduanya untuk memakai sumber bawaan. Jika keduanya dipilih, sistem mendahulukan Box Customer.</p>
                    </fieldset>
                @endif
            </div>
        </section>
        <section class="plan-panel" aria-labelledby="plan-items-title">
            <div class="plan-panel-heading">
                <div><h2 id="plan-items-title"><span class="ui-step" aria-hidden="true">03</span> Nomor part dan kebutuhan</h2><p>Sisa PCS dihitung sebagai kebutuhan satu box Not Full. Pengajuan box dibuat melalui menu Box Not Full Ekspor setelah pallet terkait dikonfirmasi.</p></div>
                <button type="button" class="btn btn-outline-primary" id="plan-add-item"><i class="bi bi-plus-lg" aria-hidden="true"></i> Tambah part</button>
            </div>
            <div class="plan-table-scroll" role="region" aria-label="Daftar part rencana delivery, geser untuk melihat semua kolom" tabindex="0">
                <table class="table plan-table">
                    <thead><tr><th scope="col">No</th><th scope="col">Nomor part</th><th scope="col">Jumlah PCS</th><th scope="col">PCS / box</th><th scope="col">Jumlah box</th><th scope="col">Aksi</th></tr></thead>
                    <tbody id="plan-items"></tbody>
                </table>
            </div>
            <div class="plan-totals" aria-live="polite">
                <span><strong id="plan-row-count">0</strong> nomor part</span>
                <span>Total PCS <strong id="plan-total-pcs">—</strong></span>
                <span>Total box <strong id="plan-total-boxes">—</strong></span>
            </div>
        </section>
        @if($finalPallets->isNotEmpty())
            <section class="plan-panel" aria-labelledby="plan-revision-title">
                <div class="plan-panel-heading"><h2 id="plan-revision-title">Penyesuaian Revisi</h2></div>
                <div class="plan-panel-body plan-fields">
                    <div>
                        <label class="form-label" for="plan-revision-pallet">Pallet untuk Kebutuhan Tambahan</label>
                        <select data-search-select id="plan-revision-pallet" name="additional_pallet_id" class="form-select">
                            <option value="">Ikuti Pembagian Pallet</option>
                            @foreach($finalPallets as $pallet)
                                <option value="{{ $pallet->id }}" @selected((string) old('additional_pallet_id') === (string) $pallet->id)>Pallet {{ $pallet->position }} · {{ $pallet->location_code }}</option>
                            @endforeach
                        </select>
                        <p class="form-text">Sistem mengisi kapasitas kebutuhan yang sudah terbagi. Bagian tambahan yang belum terbagi masuk ke pallet pilihan.</p>
                    </div>
                    <div>
                        <label class="form-label" for="plan-revision-reason">Alasan Revisi</label>
                        <textarea id="plan-revision-reason" name="revision_reason" class="form-control" maxlength="500" rows="2" required>{{ old('revision_reason') }}</textarea>
                    </div>
                </div>
            </section>
        @endif
        <section class="plan-review" id="plan-review" @if($initialSource === 'manual') hidden @endif>
            <label for="plan-reviewed"><input class="form-check-input" type="checkbox" name="reviewed" id="plan-reviewed" value="1" @checked(old('reviewed', $plan ? '1' : '') === '1')> Saya sudah mencocokkan kode rencana, customer, tanggal, nomor part, dan jumlah PCS dengan dokumen sumber.</label>
        </section>
        <div class="plan-save-bar">
            <div><strong>Periksa rencana sebelum menyimpan</strong><p id="plan-save-help">{{ $finalPallets->isNotEmpty() ? 'Jika box harus dikembalikan, revisi menunggu konfirmasi penyesuaian dari gudang.' : 'Rencana disimpan sebagai draft. Jumlah box dihitung otomatis.' }}</p></div>
            <div class="plan-inline-actions"><a class="btn btn-outline-secondary" href="{{ route('export.delivery-plans.index') }}">Kembali</a><button type="submit" class="btn btn-primary" id="plan-save" disabled>Simpan rencana</button></div>
        </div>
    </form>
    <template id="plan-row-template">
        <tr><td class="plan-row-number"></td><td><input type="search" class="form-control plan-part" maxlength="100" placeholder="Kode dokumen atau label" autocomplete="off" required><input type="hidden" class="plan-expected-part"><p class="plan-help plan-part-mapping"></p><p class="plan-row-error" aria-live="polite"></p></td>
            <td><input type="number" class="form-control plan-quantity" min="1" max="4294967295" step="1" inputmode="numeric" required></td>
            <td class="plan-capacity">—</td><td class="plan-boxes">—</td><td><button type="button" class="btn btn-sm btn-outline-danger plan-remove"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Hapus baris</span></button></td>
        </tr>
    </template>
    <script type="application/json" id="plan-bootstrap">@json(['parts' => $parts, 'rows' => $initialRows, 'snapshots' => $rows])</script>
    @if($customerReady)<script type="application/json" id="plan-customer-bootstrap">{!! json_encode($masterCustomers->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'active' => $c->is_active, 'labels' => $c->aliases->pluck('normalized')->all()])->values(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>@endif
    <noscript><div class="alert alert-warning">Aktifkan JavaScript untuk mengisi dan memeriksa rencana delivery.</div></noscript>
</div>
@endsection

@section('scripts')
@vite('resources/js/export-delivery-plan.js')
@endsection
