<section class="plan-panel" id="receiving-pending-queue" aria-labelledby="receiving-pending-title">
    <div class="plan-panel-heading"><div><h2 id="receiving-pending-title">Antrean Penempatan ke Stok</h2><span>{{ $transactions->total() }} transaksi</span></div><form method="GET" action="{{ route('export.receiving.index') }}#receiving-pending-queue"><label class="form-label" for="pending-sort">Urutan waktu transaksi dibuat</label>@if($batch)<input type="hidden" name="batch" value="{{ $batch->id }}">@endif<select class="form-select" id="pending-sort" name="pending_sort" onchange="this.form.requestSubmit()"><option value="newest" @selected($sort === 'newest')>Terbaru dahulu</option><option value="oldest" @selected($sort === 'oldest')>Terlama dahulu</option></select></form></div>
    <div class="plan-table-scroll" role="region" tabindex="0" aria-label="Antrean transaksi penempatan ekspor">
        <table class="table plan-table"><thead><tr><th>Transaksi / tujuan</th><th>Waktu transaksi</th><th>Operator</th><th>Total box</th><th>Sudah ditempatkan</th><th>Menunggu</th><th>Aksi</th></tr></thead><tbody>
        @forelse($transactions as $transaction)
            @php
                $detailUrl = match ($transaction->kind) {
                    'batch' => route('export.receiving.transactions.show', ['batch' => $transaction->transaction_id]),
                    default => route('export.receiving.transactions.legacy', ['stockBox' => $transaction->transaction_id]),
                };
                $printUrl = match ($transaction->kind) {
                    'batch' => route('export.receiving.transactions.print', ['batch' => $transaction->transaction_id]),
                    default => route('export.receiving.transactions.legacy-print', ['stockBox' => $transaction->transaction_id]),
                };
            @endphp
            <tr><th scope="row">{{ $transaction->code }}<small class="fulfillment-customer">{{ $transaction->placed_boxes > 0 ? 'Sebagian ditempatkan' : 'Menunggu penempatan ke stok' }}</small></th>
                <td>{{ $transaction->received_at->format('d/m/Y H:i') }}</td><td>{{ $transaction->operator_name }}</td>
                <td>{{ $transaction->total_boxes }}</td><td>{{ $transaction->placed_boxes }}</td><td>{{ $transaction->pending_boxes }}</td>
                <td><div class="plan-inline-actions"><a class="btn btn-sm btn-outline-primary" href="{{ $detailUrl }}" aria-label="Atur penempatan {{ $transaction->code }}">Atur penempatan</a><a class="btn btn-sm btn-outline-secondary" href="{{ $printUrl }}" target="_blank" rel="noopener" aria-label="Cetak panduan {{ $transaction->code }}">Cetak</a></div></td></tr>
        @empty<tr><td colspan="7" class="plan-empty">Tidak ada penempatan yang menunggu.</td></tr>@endforelse
        </tbody></table>
    </div>
    @if($transactions->hasPages())<div class="plan-panel-body">{{ $transactions->links('pagination::bootstrap-5') }}</div>@endif
</section>
