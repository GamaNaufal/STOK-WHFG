        <div class="shipment-metrics">
            <dl><dt>Delivery selesai</dt><dd>{{ number_format($summary->completed_deliveries) }}<small>kejadian pengiriman</small></dd></dl>
            <dl><dt>PCS terkirim netto</dt><dd>{{ number_format($summary->shipped_pcs) }}<small>PCS</small></dd></dl>
            <dl><dt>Box terkirim netto</dt><dd>{{ number_format($summary->shipped_boxes, 2, ',', '.') }}<small>box</small></dd></dl>
            <dl><dt>Dikembalikan / Redo</dt><dd>{{ number_format($summary->redo_events) }}<small>kejadian terpisah</small></dd></dl>
        </div>
        <p class="plan-help mt-2">Satu baris mewakili satu kejadian pengiriman. Redo tidak menambah jumlah delivery selesai atau barang terkirim netto.</p>
        @if($summary->legacy_events)<p class="shipment-history-note"><i class="bi bi-info-circle" aria-hidden="true"></i> {{ number_format($summary->legacy_events) }} catatan/batch lama belum memiliki tautan delivery. Jumlah barangnya tetap diperhitungkan sesuai status, jumlah delivery selesai hanya menghitung pengiriman dengan referensi delivery.</p>@endif
