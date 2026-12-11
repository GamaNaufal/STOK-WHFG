@extends('export.print.layout')
@section('title', 'Label '.($physical?->number ?? 'Pallet '.$planned->position))
@section('print-body-class', 'pallet-print-mode')
@section('print-help', 'A4 portrait · 1 label per pallet')
@section('content')
<article class="pallet-label-page">
    <div class="pallet-label-content location-label">
        @include('shared.partials.print-letterhead', ['isPdf' => false])
        <div class="location-label-context">
            @if($delivery)
                <strong>{{ $delivery->plan_code }} · {{ $delivery->customer_name }}</strong>
                <div>Tenggat delivery {{ $delivery->delivery_deadline->format('d/m/Y') }}</div>
            @else
                <strong>Stok cadangan</strong>
            @endif
        </div>
        @include('shared.partials.pallet-label-boxes', [
            'palletCode' => $physical?->number ?? 'Belum terbentuk',
            'palletDescription' => $planned ? "Pallet {$planned->position} dalam RD · {$ordinal} OF {$totalPallets}" : 'Pallet cadangan',
            'locationTitle' => $physical ? 'LOKASI PALLET' : 'LOKASI TUJUAN',
        ])
        <p class="pallet-label-printed">Dicetak {{ $printedAt->format('d/m/Y H:i') }}</p>
    </div>
</article>
@endsection
@section('print-scripts')
<script src="{{ asset('js/pages/export-pallet-print.js') }}?v={{ filemtime(public_path('js/pages/export-pallet-print.js')) }}"></script>
@endsection
