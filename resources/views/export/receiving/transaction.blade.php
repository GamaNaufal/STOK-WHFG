@extends('shared.layouts.app')
@section('title', 'Penempatan '.$receipt['code'])
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-fulfillment.css') }}">
<link rel="stylesheet" href="{{ asset('css/pages/export-receiving.css') }}?v={{ filemtime(public_path('css/pages/export-receiving.css')) }}">
@endsection
@section('content')
@php
    $sparePending = $groups->filter(fn ($group) => !$group['planned'] && $group['actionable']->isNotEmpty());
    $spareGroups = $sparePending->reject(fn ($group) => $group['picking_issue']);
    $createdPallets = session('export_receiving_created_pallets', []);
    $palletsForBatch = $batch && ($createdPallets['batch'] ?? null) === $batch->id ? $createdPallets['pallets'] : [];
    $isDelivery = !empty($receipt['delivery']);
    $backUrl = $isDelivery && auth()->user()->canAccessRoute('export.fulfillment.placement-queue')
        ? route('export.fulfillment.placement-queue', ['delivery' => $receipt['delivery']->id])
        : route('export.receiving.index').'#receiving-pending-queue';
@endphp
<div class="delivery-plan-page receiving-page"
    data-spare-draft-key="{{ auth()->id().'.'.$receipt['code'] }}"
    data-spare-pending-keys="{{ $sparePending->pluck('key')->toJson() }}"
    data-spare-created-pallets="{{ json_encode($palletsForBatch, JSON_THROW_ON_ERROR) }}">
    <header class="plan-header">
        <div>
            <span class="plan-eyebrow">{{ $isDelivery ? 'Delivery Schedule Ekspor' : 'Penerimaan Transfer Box Ekspor' }}</span>
            <h1>{{ $isDelivery ? 'Atur Penempatan' : 'Penempatan ke stok' }} {{ $receipt['code'] }}</h1>
            <p>{{ $batch ? 'Diproses ' : '' }}{{ $receipt['received_at']->format('d/m/Y H:i') }}@if($receipt['operator']) · {{ $receipt['operator'] }}@endif</p>
            @if(!empty($receipt['box_received_dates']))
                <p>Tanggal masuk box <strong>{{ $receipt['box_received_dates'] }}</strong></p>
            @endif
            @if(!empty($receipt['delivery']))
                <p>{{ $receipt['delivery']->plan_code }} · {{ $receipt['delivery']->customer_name }}</p>
            @endif
        </div>
        <div class="plan-inline-actions"><a class="btn btn-outline-primary" href="{{ $backUrl }}">Kembali ke antrean</a>@if(!empty($receipt['print_url']))<a class="btn btn-primary" href="{{ $receipt['print_url'] }}" target="_blank" rel="noopener" data-placement-guide-link="{{ $receipt['print_url'] }}">Cetak panduan</a>@endif</div>
    </header>
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
    @if(!empty($receipt['waiting_stock']))
        <p class="alert alert-info">Reservasi belum lengkap. Tunggu stok sebelum mengambil box.</p>
    @elseif(!empty($receipt['picking_fingerprint']))
        <div class="alert alert-info">
            @if($receipt['picking_start_needed'] && auth()->user()->canAccessRoute($receipt['start_route']))
                <form method="POST" action="{{ route($receipt['start_route'], ['notice' => $receipt['notice_id'], 'pallet' => $receipt['pallet_id']]) }}">
                    @csrf
                    <input type="hidden" name="fingerprint" value="{{ $receipt['picking_fingerprint'] }}">
                    <p>Mulai persiapan sebelum mengambil box agar pallet sumber dan tujuan terkunci selama pengambilan.</p>
                    <button type="submit" class="btn btn-primary">{{ !empty($receipt['automatic_preparation']) ? 'Mulai Persiapan' : 'Mulai Picking' }}</button>
                </form>
            @elseif(!$receipt['picking_start_needed'])
                Picking sedang berjalan. Konfirmasikan penempatan setelah box tiba di tujuan.
            @endif
        </div>
    @endif
    @if(!empty($receipt['automatic_preparation']) && $receipt['sources']->isNotEmpty())
        <section class="plan-panel mb-3" aria-labelledby="placement-source-title">
            <div class="plan-panel-heading"><h2 id="placement-source-title">Pallet sumber</h2></div>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-labelledby="placement-source-title">
                <table class="table plan-table">
                    <thead><tr><th scope="col">Pallet</th><th scope="col">Lokasi</th><th scope="col">Box yang diambil</th><th scope="col">Verifikasi</th></tr></thead>
                    <tbody>
                        @foreach($receipt['sources'] as $source)
                            <tr><th scope="row">{{ $source['number'] }}</th><td>{{ $source['location'] }}</td><td>{{ $source['count'] }}</td>
                                <td>{{ $source['scans'] ? 'Scan '.$source['scans'].' ID Box' : 'Ambil seluruh isi · Tanpa scan satuan' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    <div class="fulfillment-summary"><div><span>Total box</span><strong>{{ $receipt['total'] }}</strong></div><div><span>Menunggu penempatan / pemindahan</span><strong>{{ $receipt['pending'] }}</strong></div><div><span>Sudah ditempatkan</span><strong>{{ $receipt['placed'] }}</strong></div>@if($receipt['redirected'])<div><span>Di transaksi rekomendasi</span><strong>{{ $receipt['redirected'] }}</strong></div>@endif</div>
    @if($receipt['pending'] === 0 && !$receipt['redirected'] && !$receipt['qa'])<div class="alert alert-success" role="status">Seluruh box pada transaksi ini sudah ditempatkan.</div>@elseif($receipt['redirected'])<p class="alert alert-info">{{ $receipt['redirected'] }} box dari penerimaan lama sudah dialokasikan. Lanjutkan di Delivery Schedule Ekspor, Antrean Penempatan.</p>@endif
    @if($receipt['qa'])
        <p class="alert alert-warning"><strong>{{ $receipt['qa'] }} box terkait penanganan QA.</strong> Untuk box yang masih berstatus expired, hubungi Admin Warehouse agar ditangani melalui Expired Box dan Handle.</p>
    @endif
    @if($sparePending->isNotEmpty())
        <p class="plan-help mb-3">Ikuti tujuan wajib jika seluruh tambahan masih muat. Jika tambahan tidak muat, pilih tujuan baru atau bagi box per nomor part. Pilihan yang masih sesuai aturan akan dipulihkan di tab ini setelah konfirmasi.</p>
        <form method="POST" action="{{ $receipt['print_url'] }}" target="_blank" data-spare-print-form hidden>@csrf<input type="hidden" name="spare_placements_json" value="[]"></form>
    @endif
    <h2 class="visually-hidden">Daftar box dan tujuan penempatan</h2>
    @foreach($groups as $group)@include('export.receiving.group')@endforeach
    @if($spareGroups->count()>1)
        <form method="POST" action="{{ route('export.receiving.place-bulk') }}" class="plan-panel plan-panel-body" data-placement-form data-spare-confirm-all hidden>
            @csrf
            @if($batch)<input type="hidden" name="return_batch" value="{{ $batch->id }}">@elseif($returnBox)<input type="hidden" name="return_box" value="{{ $returnBox }}">@endif
            <input type="hidden" name="placements_json" value="[]">
            <p class="plan-help">Pilihan tiap part dapat dikonfirmasi sekaligus setelah seluruh box cadangan sudah diletakkan sesuai tujuan. Box yang mendapat alokasi rencana tetap dikonfirmasi pada kelompok tujuannya.</p>
            <button type="submit" class="btn btn-primary">Konfirmasi seluruh {{ $spareGroups->sum(fn($group)=>$group['actionable']->count()) }} box cadangan sudah ditempatkan</button>
        </form>
    @endif
</div>
@endsection
@section('scripts')@vite('resources/js/export-stock-receiving.js')@endsection
