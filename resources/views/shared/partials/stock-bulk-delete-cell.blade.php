@if(isset($number))
    <td data-bulk-cell hidden>
        <label class="stock-bulk-check">
            <input class="form-check-input" type="checkbox" data-bulk-box value="{{ $number }}" aria-label="Pilih box {{ $number }}">
        </label>
    </td>
@else
    <th scope="col" data-bulk-cell hidden>
        <label class="stock-bulk-check" title="Pilih semua di halaman ini">
            <input class="form-check-input" type="checkbox" data-bulk-page aria-label="Pilih semua di halaman ini">
        </label>
    </th>
@endif
