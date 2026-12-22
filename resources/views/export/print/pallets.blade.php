@extends('export.print.layout')
@section('title', $showOperationalDetails ? 'Rincian pallet '.($delivery->plan_code ?? 'RD-'.$delivery->id) : 'Rincian pallet')
@section('print-body-class', 'pallet-print-mode')
@section('print-help', $pallets->count().' pallet · A4 portrait · 1 halaman per pallet')
@section('content')
    @php
        $palletTargets = app(\App\Services\DeliveryAnnouncementDisplay::class)->targets('export', [$delivery->id])->get($delivery->id, collect());
    @endphp
    @foreach($pallets as $pallet)
        @php
            $palletInstructions = app(\App\Services\DeliveryAnnouncementDisplay::class)->notes($delivery, 'export_print_pallet', auth()->user(),
                $pallet->fulfillmentBoxes->pluck('box_number'), $pallet->items->pluck('part_number'), 'Pallet '.$pallet->position, $palletTargets);
            $boxCount = (int) $pallet->items->sum('box_quantity');
            $totalPcs = (int) $pallet->items->sum(fn ($item) => $item->box_quantity * $item->pcs_per_box);
            $ordinal = $printNumbering['print_number'] ?? $palletOrder->get($pallet->id);
            $totalPallets = $printNumbering['print_total'] ?? $palletOrder->count();
            $numberLength = max(strlen((string) $ordinal), strlen((string) $totalPallets));
        @endphp
        <article class="pallet-label-page" aria-label="Pallet {{ $ordinal }} of {{ $totalPallets }}">
            <div class="pallet-label-content">
                <header @class(['pallet-label-header', 'pallet-label-header--plan' => !$showOperationalDetails])>
                    <span class="pallet-label-caption">CUSTOMER</span>
                    <h1>{{ $delivery->customer_name }}</h1>
                    <div class="pallet-label-address" aria-label="Alamat customer">
                        @foreach($addressLines as $line)<div>{{ $line }}</div>@endforeach
                    </div>
                    @if($showOperationalDetails)
                        <dl class="pallet-label-meta">
                            <div><dt>Kode RD</dt><dd>{{ $delivery->plan_code ?? 'RD-'.$delivery->id }}</dd></div>
                            <div><dt>Pallet rencana</dt><dd>Pallet {{ $pallet->position }}</dd></div>
                            <div><dt>Lokasi</dt><dd>{{ $pallet->location_code }}</dd></div>
                            <div><dt>Revisi</dt><dd>D{{ $delivery->revision }}/P{{ $planning->revision }}</dd></div>
                            <div><dt>Kode pallet fisik</dt><dd>{{ $physicalPallets->get($pallet->id)?->number ?? 'Belum terbentuk' }}</dd></div>
                        </dl>
                    @endif
                </header>
                @include('export.print.pallet-items', ['items' => $pallet->items])
                @if($palletInstructions->isNotEmpty())
                    <x-delivery-announcement-notes :delivery="$delivery" surface="export_print_pallet" :instructions="$palletInstructions" print />
                @endif
                <footer class="pallet-label-footer">
                    @include('shared.partials.print-letterhead', ['isPdf' => false])
                    <div class="pallet-label-sequence" style="--pallet-number-length: {{ $numberLength }}" aria-label="{{ $ordinal }} of {{ $totalPallets }}">
                        <strong>{{ $ordinal }}</strong><span>OF</span><strong>{{ $totalPallets }}</strong>
                    </div>
                    <div class="pallet-label-approval">
                        <div class="pallet-label-date">
                            <span>DELIVERY DATE</span>
                            <strong>{{ $delivery->delivery_deadline->format('d-M-Y') }}</strong>
                            @unless($showOperationalDetails)
                                <p class="pallet-label-planned-number">Pallet {{ $printNumbering['print_number'] ?? $pallet->position }}</p>
                            @endunless
                        </div>
                        @include('export.print.pallet-signatures')
                    </div>
                    <p class="pallet-label-printed">Dicetak {{ $printedAt->format('d/m/Y H:i') }}</p>
                </footer>
            </div>
        </article>
    @endforeach
@endsection
@section('print-scripts')
<script src="{{ asset('js/pages/export-pallet-print.js') }}?v={{ filemtime(public_path('js/pages/export-pallet-print.js')) }}"></script>
@endsection
