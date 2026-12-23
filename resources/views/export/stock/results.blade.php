@php
    $canDeleteBoxes = auth()->user()->canAccess('export_stock_delete_box');
    $canMoveBoxes = auth()->user()->canAccess('export_stock_box_move_batch');
    $canSelectBoxes = $filters['mode'] === 'box' && ($canDeleteBoxes || $canMoveBoxes);
    $sortRoute = 'export.stock.index';
    $sortParams = \Illuminate\Support\Arr::except($filters, ['box_sort']);
    $sortParam = 'sort';
    $currentSort = $filters['sort'] ?: ($filters['mode'] === 'box' ? 'received_asc' : '');
@endphp
<div class="plan-panel-heading">
    <h2>{{ $filters['mode']==='pallet' ? 'Stok berdasarkan pallet' : 'Daftar stok ekspor' }}</h2>
    <span>{{ $resultCount }} box
        @if($palletGroups)
            · {{ $palletGroups->total() }} kelompok
        @endif
    </span>
    @if($canSelectBoxes)
        <button type="button" class="btn btn-outline-primary" data-bulk-toggle aria-pressed="false" hidden>Pilih Box</button>
    @endif
</div>
@if($canSelectBoxes)
    @include('shared.partials.stock-bulk-delete-controls')
@endif
@if($filters['mode']==='pallet')
    <div class="plan-table-scroll stock-pallet-overview" role="region" tabindex="0" aria-label="Daftar pallet ekspor">
        <table class="table plan-table">
            <thead><tr>
                @foreach(['pallet' => 'Pallet', 'location' => 'Lokasi', 'category' => 'Kategori / reservasi', 'total_box' => 'Jumlah box', 'total_pcs' => 'Total PCS'] as $column => $label)
                    @include('export.stock.sort-heading')
                @endforeach
                <th scope="col">Aksi</th>
            </tr></thead>
            <tbody>
                @forelse($palletGroups as $group)
                    @php($pallet = $group->currentPallet)
                    @php($reservations = $reservationGroups->get($pallet?->id ?? 'unplaced', collect()))
                    @php($contentsUrl = route('export.stock.pallet-boxes', ['pallet' => $pallet?->id ?? 'unplaced'] + $filters))
                    <tr>
                        <th scope="row">{{ $pallet?->display_name ?? 'Belum ditempatkan' }}</th>
                        <td>{{ $pallet?->location_code ?? 'Belum ada lokasi fisik' }}</td>
                        <td>
                            <span class="fulfillment-status {{ $pallet?->plannedPallet?->ready_at ? 'fulfillment-status-complete' : '' }}">{{ $pallet?->plannedPallet?->ready_at ? 'Tersimpan' : 'Stok cadangan' }}</span>
                            @if($reservations->isEmpty() && $pallet?->plannedPallet?->palletPlan?->deliveryPlan)
                                <small class="fulfillment-customer">Rencana delivery · {{ $pallet->plannedPallet->palletPlan->deliveryPlan->plan_code }}</small>
                            @endif
                            @foreach($reservations as $reservation)
                                <small class="fulfillment-customer">{{ $pallet?->plannedPallet?->ready_at ? 'Rencana delivery' : 'Memiliki reservasi' }} · {{ $reservation->pallet->palletPlan->deliveryPlan->plan_code }}
                                    · Pallet {{ $reservation->pallet->position }} · Lokasi {{ $reservation->pallet->location_code }}
                                    · {{ $reservation->reserved_box_count }} box</small>
                            @endforeach
                        </td>
                        <td><strong>{{ number_format($group->matched_box_count, 0, ',', '.') }} box</strong>@if($pallet && $hasFilters)<small class="fulfillment-customer">dari {{ $pallet->boxes_count }} box fisik di pallet</small>@endif</td>
                        <td>{{ number_format($group->matched_pcs_quantity, 0, ',', '.') }} PCS</td>
                        <td><a class="btn btn-sm btn-outline-primary" href="{{ $contentsUrl }}" data-export-stock-pallet="{{ $contentsUrl }}" aria-label="Lihat detail {{ $pallet?->display_name ?? 'box belum ditempatkan' }}{{ $pallet ? ' di lokasi '.$pallet->location_code : '' }}" aria-haspopup="dialog" aria-controls="export-stock-box-modal">Lihat detail</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6">@include('export.stock.empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($palletGroups->hasPages())<div class="plan-panel-body">{{ $palletGroups->links('pagination::bootstrap-5') }}</div>@endif
@else
    @include('export.stock.table', ['showPhysical' => true, 'showBulkSelection' => $canSelectBoxes])
    @if($boxes->hasPages())<div class="plan-panel-body">{{ $boxes->links('pagination::bootstrap-5') }}</div>@endif
@endif
