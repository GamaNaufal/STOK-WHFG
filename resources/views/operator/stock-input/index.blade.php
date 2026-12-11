@extends('shared.layouts.app')

@section('title', 'Input Stok - Warehouse FG Yamato')

@section('content')
<div class="container-fluid stock-input-page">
    @include('operator.stock-input.partials.header')

    @if(auth()->user()->canAccess('stock_input_print') && ($savedLabelPallet = session('stock_input_label_pallet')))
        <div class="alert alert-success d-flex flex-wrap align-items-center gap-2 mt-3" role="status">
            <span>Pallet <strong>{{ $savedLabelPallet['number'] }}</strong> sudah tersimpan.</span>
            <a class="btn btn-outline-primary" href="{{ route('stock-pallets.label', ['pallet' => $savedLabelPallet['id'], 'from' => 'input']) }}" target="_blank" rel="noopener">
                <i class="bi bi-printer" aria-hidden="true"></i> Cetak Label
            </a>
        </div>
    @endif

    <div class="row g-4 mt-0">
        <!-- Main Content -->
        <div class="col-12">
            <div class="card shadow stock-input-workspace" style="border: none; border-radius: 12px; overflow: hidden;">
                <div class="card-body" style="padding: 30px;">
                    @include('operator.stock-input.partials.scanner')
                    @include('operator.stock-input.partials.pallet')
                    @include('operator.stock-input.partials.location')
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/operator-stock-input.css') }}?v={{ filemtime(public_path('css/pages/operator-stock-input.css')) }}">
@endsection

@section('scripts')
@include('shared.partials.scan-feedback')
<script src="{{ asset('vendor/jquery-3.6.0/dist/jquery.min.js') }}"></script>
<script>
    window.stockInputConfig = {
        csrfToken: '{{ csrf_token() }}',
        scanBarcodeUrl: '{{ route("stock-input.scan-barcode") }}',
        scanPartUrl: '{{ route("stock-input.scan-part") }}',
        searchExistingPalletUrl: '{{ route("stock-input.search-existing-pallet") }}',
        selectExistingPalletUrl: '{{ route("stock-input.select-existing-pallet") }}',
        getPalletDataUrl: '{{ route("stock-input.get-pallet-data") }}',
        destinationLabelUrl: '{{ route("stock-input.destination-label") }}',
        browserPrintCssUrl: '{{ asset("css/browser-print.css") }}',
        clearSessionUrl: '{{ route("stock-input.clear-session") }}',
        storeUrl: '{{ route("stock-input.store") }}',
        indexUrl: '{{ route("stock-input.index") }}',
        locationSearchUrl: '/api/locations/search'
    };
</script>
<script src="{{ asset('js/pages/operator-stock-input.js') }}?v={{ filemtime(public_path('js/pages/operator-stock-input.js')) }}"></script>
@endsection
