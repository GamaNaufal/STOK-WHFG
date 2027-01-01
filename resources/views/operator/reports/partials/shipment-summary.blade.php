<div class="shipment-metrics" @if($summary === null) aria-hidden="true" @endif>
    @foreach([
        ['Delivery selesai', 'completed_deliveries', 'kejadian pengiriman'],
        ['PCS terkirim netto', 'shipped_pcs', 'PCS'],
        ['Box terkirim netto', 'shipped_boxes', 'box'],
        ['Dikembalikan / Redo', 'redo_events', 'kejadian terpisah'],
    ] as [$title, $key, $unit])
        <dl>
            <dt>{{ $title }}</dt>
            <dd>
                @if($summary === null)
                    <span class="ui-skeleton"></span>
                @else
                    {{ $key === 'shipped_boxes' ? number_format($summary->$key, 2, ',', '.') : number_format($summary->$key) }}
                @endif
                <small>{{ $unit }}</small>
            </dd>
        </dl>
    @endforeach
</div>
<p class="plan-help mt-2">Satu baris mewakili satu kejadian pengiriman. Redo tidak menambah jumlah delivery selesai atau barang terkirim netto.</p>
@if($summary?->legacy_events)
    <p class="shipment-history-note"><i class="bi bi-info-circle" aria-hidden="true"></i> {{ number_format($summary->legacy_events) }} catatan/batch lama belum memiliki tautan delivery. Jumlah barangnya tetap diperhitungkan sesuai status, jumlah delivery selesai hanya menghitung pengiriman dengan referensi delivery.</p>
@endif
