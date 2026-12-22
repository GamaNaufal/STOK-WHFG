@if($palletPrintLinks)
    <a class="btn btn-outline-primary" href="{{ route('export.pallet-plans.print', $delivery) }}" target="_blank" rel="noopener">Cetak semua pallet</a>
@endif
