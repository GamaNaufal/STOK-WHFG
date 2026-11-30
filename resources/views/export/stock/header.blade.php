<header class="plan-header stock-header export-stock-view-header">
    <div><span class="plan-eyebrow">Pengiriman ekspor</span><h1>Stok Ekspor</h1><p>Pantau stok yang tersedia dan kesiapan delivery per customer.</p></div>
    <div class="plan-inline-actions">
        @if(auth()->user()->canAccess('export_stock_manage'))
            <a class="btn btn-outline-primary" href="{{ route('export.stock.box-history') }}"><i class="bi bi-clock-history" aria-hidden="true"></i> Riwayat box</a>
        @endif
        @if(auth()->user()->canAccessRoute('export.receiving.index'))
            <a class="btn btn-outline-primary" href="{{ route('export.receiving.index') }}"><i class="bi bi-upc-scan" aria-hidden="true"></i> Penerimaan Transfer Box Ekspor</a>
        @endif
    </div>
</header>
@if(app(\App\Services\ExportCustomerStockPolicy::class)->ready())
    <nav class="segmented-navigation export-stock-view-switch" data-view-switch="{{ $stockView === 'reservations' ? 'end' : 'start' }}" data-view-param="customer_view" data-stay-on-current-view aria-label="Tampilan stok ekspor">
        <span class="segmented-navigation-thumb" aria-hidden="true"></span>
        <a href="{{ route('export.stock.index') }}" data-view-link="start" @if($stockView === 'stock') aria-current="page" @endif>Daftar stok</a>
        <a href="{{ route('export.stock.index', ['customer_view' => 'reservations']) }}" data-view-link="end" @if($stockView === 'reservations') aria-current="page" @endif>Reservasi customer</a>
    </nav>
@endif
