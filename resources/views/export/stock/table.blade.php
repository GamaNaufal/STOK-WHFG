<div class="plan-table-scroll" role="region" tabindex="0" aria-label="{{ $showPhysical ? 'Stok box ekspor' : 'Isi box pallet' }}">
    <table class="table plan-table">
        <thead><tr>
            @if($showBulkSelection ?? false) @include('shared.partials.stock-bulk-delete-cell') @endif
            @foreach(['box_number' => 'ID Box', 'part' => 'Nomor part', 'pcs' => 'PCS', 'received' => 'Pertama diterima'] as $column => $label)
                @include('export.stock.sort-heading')
            @endforeach
            @if($showPhysical)
                @include('export.stock.sort-heading', ['column' => 'location', 'label' => 'Lokasi fisik'])
            @endif
            @include('export.stock.sort-heading', ['column' => 'status', 'label' => 'Status'])
            <th scope="col">Aksi</th>
        </tr></thead>
        <tbody>
            @forelse($boxes as $box)
                <tr>
                    @if($showBulkSelection ?? false) @include('shared.partials.stock-bulk-delete-cell', ['number' => $box->box_number]) @endif
                    <th scope="row">{{ $box->box_number }}</th>
                    <td>{{ $box->part_number }}</td>
                    <td>{{ number_format($box->pcs_quantity, 0, ',', '.') }} @if($box->is_not_full)<span class="badge bg-warning text-dark">Not Full</span>@endif</td>
                    <td>{{ $box->first_received_at->format('d/m/Y H:i') }}</td>
                    @if($showPhysical)<td>{{ $box->currentPallet ? $box->currentPallet->display_name.' · '.$box->currentPallet->location_code : 'Menunggu penempatan' }}</td>@endif
                    <td>@include('export.stock.box-status')</td>
                    <td><button type="button" class="btn btn-sm btn-outline-primary" data-export-stock-box="{{ route('export.stock.show', $box) }}" aria-label="Lihat box ekspor {{ $box->box_number }}" aria-haspopup="dialog" aria-controls="export-stock-box-modal">Lihat box</button></td>
                </tr>
            @empty
                <tr>@if($showBulkSelection ?? false)<td data-bulk-cell hidden></td>@endif<td colspan="{{ $showPhysical ? 7 : 6 }}">@include('export.stock.empty', ['hasFilters' => $hasFilters ?? true])</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
