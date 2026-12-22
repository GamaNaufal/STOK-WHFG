@if($palletPrintLinks)
    <a @class(['btn', 'btn-outline-primary', 'btn-sm' => !empty($compact)]) href="{{ route('export.pallet-plans.print', $delivery) }}"
        target="_blank" rel="noopener" @if(!empty($compact)) aria-label="Cetak semua pallet" title="Hanya pallet terkonfirmasi yang dicetak. Total mengikuti draft tersimpan." @endif>
        @if(!empty($compact))
            <span class="d-sm-none">Cetak semua</span>
            <span class="d-none d-sm-inline">Cetak semua pallet</span>
        @else
            Cetak semua pallet
        @endif
    </a>
@endif
