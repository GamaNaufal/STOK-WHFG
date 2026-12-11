@extends('export.print.layout')
@section('title', 'Label '.$pallet->pallet_number)
@section('print-body-class', 'pallet-print-mode')
@section('print-help', 'A4 portrait · 1 label per pallet')
@section('content')
<article class="pallet-label-page">
    <div class="pallet-label-content location-label">
        @include('shared.partials.print-letterhead', ['isPdf' => false])
        @include('shared.partials.pallet-label-boxes', ['palletCode' => $pallet->pallet_number, 'locationCode' => $locationCode, 'locationTitle' => $locationTitle])
        <p class="pallet-label-printed">Dicetak {{ $printedAt->format('d/m/Y H:i') }}</p>
    </div>
</article>
@endsection
@section('print-scripts')
<script src="{{ asset('js/pages/export-pallet-print.js') }}?v={{ filemtime(public_path('js/pages/export-pallet-print.js')) }}"></script>
@endsection
