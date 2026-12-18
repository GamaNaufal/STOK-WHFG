<table class="pallet-label-items">
    <colgroup><col class="label-col-no"><col class="label-col-part"><col class="label-col-quantity"><col class="label-col-quantity"><col class="label-col-quantity"></colgroup>
    <thead><tr><th scope="col">No.</th><th scope="col">Nomor part<br><span>Part No.</span></th><th scope="col" class="number">PCS / box</th><th scope="col" class="number">Jumlah box<br><span>Qty Box</span></th><th scope="col" class="number">Total PCS<br><span>Qty Export</span></th></tr></thead>
    <tbody>
        @foreach($items as $item)
            <tr><td>{{ $loop->iteration }}</td><th scope="row">{{ ($deliveryItems ?? null)?->get($item->part_setting_id)?->printPartNumber($item->part_number) ?? $item->part_number }}</th>
                <td class="number">{{ number_format($item->pcs_per_box, 0, ',', '.') }}</td>
                <td class="number">{{ number_format($item->box_quantity, 0, ',', '.') }}</td>
                <td class="number">{{ number_format($item->box_quantity * $item->pcs_per_box, 0, ',', '.') }}</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr><th colspan="3" scope="row">Total {{ $items->count() }} baris part</th><td class="number">{{ number_format($boxCount, 0, ',', '.') }}</td><td class="number">{{ number_format($totalPcs, 0, ',', '.') }}</td></tr></tfoot>
</table>
