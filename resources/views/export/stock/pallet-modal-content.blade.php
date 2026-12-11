<div class="stock-pallet-detail-heading">
    <h3>{{ $physicalPallet?->display_name ?? 'Belum ditempatkan' }}</h3>
    <p>{{ $physicalPallet ? 'Lokasi '.$physicalPallet->location_code : 'Box belum memiliki pallet fisik.' }}</p>
    @if($physicalPallet && !$physicalPallet->export_planned_pallet_id)
        <p>{{ $physicalPallet->capacityLabel($physicalPallet->boxes_count) }}</p>
    @endif
    @if($physicalPallet?->plannedPallet?->palletPlan?->deliveryPlan)
        <p>{{ $physicalPallet->plannedPallet->palletPlan->deliveryPlan->plan_code }}</p>
    @endif
    @include('export.stock.pallet-admin-action')
    @if($physicalPallet && !$physicalPallet->retired_at)
        @include('export.print.pallet-actions', ['physicalTarget' => $physicalPallet])
    @endif
</div>
<div class="stock-pallet-contents">@include('export.stock.pallet-boxes')</div>
