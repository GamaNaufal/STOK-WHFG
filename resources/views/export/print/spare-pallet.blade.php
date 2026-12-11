@extends('export.print.layout')
@section('title', 'Rincian '.$physical->number)
@section('print-body-class', 'pallet-print-mode')
@section('print-help', 'A4 portrait · 1 halaman per pallet')
@section('content')
<article class="pallet-label-page">
    <div class="pallet-label-content">
        <header class="pallet-label-header">
            <span class="pallet-label-caption">STOK CADANGAN EKSPOR</span>
            <h1>{{ $physical->number }}</h1>
            <dl class="pallet-label-meta">
                <div><dt>Jenis pallet</dt><dd>Pallet cadangan</dd></div>
                <div><dt>Lokasi</dt><dd>{{ $locationCode }}</dd></div>
            </dl>
        </header>
        @include('export.print.pallet-items')
        <footer class="pallet-label-footer">
            @include('shared.partials.print-letterhead', ['isPdf' => false])
            <div class="spare-label-identity"><strong>{{ $physical->number }}</strong><span>Lokasi {{ $locationCode }}</span></div>
            <div class="pallet-label-approval">
                <div class="pallet-label-date"><span>STOK CADANGAN</span><strong>{{ number_format($boxCount, 0, ',', '.') }} box</strong></div>
                @include('export.print.pallet-signatures')
            </div>
            <p class="pallet-label-printed">Dicetak {{ $printedAt->format('d/m/Y H:i') }}</p>
        </footer>
    </div>
</article>
@endsection
@section('print-scripts')
<script src="{{ asset('js/pages/export-pallet-print.js') }}?v={{ filemtime(public_path('js/pages/export-pallet-print.js')) }}"></script>
@endsection
