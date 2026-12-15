<p class="receiving-table-note">{{ $boxes->total() }} box sesuai filter.</p>
@include('export.stock.table', [
    'showPhysical' => false,
    'sortRoute' => 'export.stock.pallet-boxes',
    'sortParams' => ['pallet' => $physicalPallet?->id ?? 'unplaced'] + $filters,
    'sortParam' => 'box_sort',
    'currentSort' => $filters['box_sort'] ?: 'received_asc',
])
@if($boxes->hasPages())<div class="plan-panel-body">{{ $boxes->links('pagination::bootstrap-5') }}</div>@endif
