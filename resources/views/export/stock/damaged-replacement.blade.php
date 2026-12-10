@extends('export.stock.admin-layout')
@section('title', 'Pilih Box Pengganti')

@section('stock-header')
<header class="plan-header">
    <div>
        <span class="plan-eyebrow">Stok Ekspor</span>
        <h1>Pilih Box Pengganti</h1>
        <p>ID Box Rusak {{ $replacement->damagedBox->box_number }} · {{ $replacement->damagedBox->part_number }} · {{ $replacement->damagedBox->pcs_quantity }} PCS</p>
    </div>
    @if($delivery && auth()->user()->canAccess('export_fulfillment'))
        <a class="btn btn-outline-primary" href="{{ route('export.fulfillment.show', $delivery) }}">Lihat Detail Delivery</a>
    @endif
</header>
@endsection

@section('stock-body')
@if($delivery)
    <p><strong>{{ $delivery->plan_code }} · {{ $delivery->customer_name }}</strong> · Pallet {{ $item->pallet->position }} · {{ $item->pallet->location_code }}</p>
@endif

@if($replacement->replacementBox)
    <div class="alert alert-info" role="status">
        Penggantian tercatat dengan ID Box <strong>{{ $replacement->replacementBox->box_number }}</strong> · {{ $replacement->replacementBox->customer_owner_label }}.
        @if($replacement->replacementBox->fulfillment?->awaitsQueueAcknowledgment())
            Tinjau alokasi di Perencanaan Pallet untuk mengaktifkan antrean.
        @elseif($replacement->replacementBox->fulfillment && ! $replacement->replacementBox->fulfillment->placed_at)
            Lanjutkan penempatan dan konfirmasi kesiapan pallet.
            @if($item && $replacement->replacementBox->fulfillment->allocation_notice_id && auth()->user()->canAccess('export_stock_input'))
                <a href="{{ route('export.receiving.transactions.recommendation', [$replacement->replacementBox->fulfillment->allocation_notice_id, $item->pallet]) }}">Buka Transaksi Picking dan Penempatan</a>
            @endif
        @endif
    </div>
@elseif(!$needed)
    <p class="alert alert-info" role="status">Kebutuhan pallet ini sudah terpenuhi atau rencana telah berubah.</p>
@else
    @php
        $sourceLabel = match ($delivery->automaticStockSource()) {
            \App\Models\ExportDeliveryPlan::STOCK_SOURCE_CUSTOMER_THEN_GENERAL => 'Box Customer lebih dulu, lalu Box Umum',
            \App\Models\ExportDeliveryPlan::STOCK_SOURCE_GENERAL => 'Box Umum',
            default => $ownerId ? 'Box Customer' : 'Box Umum',
        };
    @endphp
    <p class="alert alert-warning" role="status"><strong>Menunggu Box Pengganti.</strong> Pallet perlu dikonfirmasi siap setelah isi pallet memenuhi kebutuhan.</p>

    <section class="plan-panel">
        <div class="plan-panel-heading"><h2>Rekomendasi FIFO</h2></div>
        <div class="plan-panel-body">
            <p>Sumber stok di rencana delivery · {{ $sourceLabel }}</p>
            @if($fifo)
                <p><strong>{{ $fifo->box_number }}</strong> · {{ $fifo->customer_owner_label }} · {{ $fifo->currentPallet?->location_code ?? 'Belum ditempatkan' }} · Diterima {{ $fifo->first_received_at->format('d/m/Y H:i') }}</p>
                <form method="POST" action="{{ route('export.stock.damaged-assign', $replacement) }}">
                    @csrf
                    <input type="hidden" name="mode" value="fifo">
                    <input type="hidden" name="candidate" value="{{ $fifo->id }}:{{ $fifo->revision }}">
                    <input type="hidden" name="pallet_revision" value="{{ $item->pallet->fulfillment_revision }}">
                    <input type="hidden" name="plan_revision" value="{{ $item->pallet->palletPlan->revision }}">
                    <button type="submit" class="btn btn-primary">Gunakan Rekomendasi FIFO</button>
                </form>
            @else
                <p class="mb-0">Belum ada box yang memenuhi aturan FIFO dan sumber stok rencana ini.</p>
            @endif
        </div>
    </section>

    <section class="plan-panel">
        <div class="plan-panel-heading"><h2>Pilih Manual</h2></div>
        <form method="GET" class="plan-panel-body" action="{{ route('export.stock.damaged-replacement', $replacement) }}">
            <label for="damage-candidate-search" class="form-label">Cari ID Box atau Nama Customer Pemilik</label>
            <div class="receiving-field-action">
                <input id="damage-candidate-search" type="search" name="q" class="form-control" maxlength="100" value="{{ $search }}">
                <button type="submit" class="btn btn-outline-primary">Cari</button>
            </div>
        </form>
        @if($candidates->isEmpty())
            <p class="plan-panel-body">Tidak ada box yang cocok dengan pencarian dan kebutuhan pallet.</p>
        @else
            <form method="POST" action="{{ route('export.stock.damaged-assign', $replacement) }}">
                @csrf
                <input type="hidden" name="mode" value="manual">
                <input type="hidden" name="pallet_revision" value="{{ $item->pallet->fulfillment_revision }}">
                <input type="hidden" name="plan_revision" value="{{ $item->pallet->palletPlan->revision }}">
                <div class="plan-table-scroll" role="region" tabindex="0" aria-label="Pilihan box pengganti">
                    <table class="table plan-table">
                        <thead><tr><th scope="col">Pilih</th><th scope="col">ID Box</th><th scope="col">Pemilik Stok</th><th scope="col">Lokasi</th><th scope="col">Diterima</th></tr></thead>
                        <tbody>
                            @foreach($candidates as $candidate)
                                @php
                                    $candidateOwner = $candidate->customerReservation ? (int) $candidate->customerReservation->export_customer_id : null;
                                    $otherOwner = $candidateOwner !== $ownerId;
                                    $option = $candidate->id.':'.$candidate->revision;
                                @endphp
                                <tr>
                                    <td><input type="radio" class="form-check-input" name="candidate" value="{{ $option }}" required
                                               aria-label="Pilih box {{ $candidate->box_number }}" @checked(old('mode') === 'manual' && old('candidate') === $option)
                                               @disabled($otherOwner && !$canUseOtherOwner)></td>
                                    <th scope="row">{{ $candidate->box_number }}</th>
                                    <td>{{ $candidate->customer_owner_label }}
                                        @if($otherOwner && !$canUseOtherOwner)<small class="d-block text-muted">Perlu izin Ambil Dari Stok Lain</small>
                                        @elseif($otherOwner)<small class="d-block text-muted">Perlu alasan</small>
                                        @elseif($candidateOwner)<small class="d-block text-muted">Customer tujuan</small>@endif
                                    </td>
                                    <td>{{ $candidate->currentPallet?->location_code ?? 'Belum ditempatkan' }}</td>
                                    <td>{{ $candidate->first_received_at->format('d/m/Y H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="plan-panel-body">
                    <label for="damage-manual-reason" class="form-label">Alasan Pemilihan Manual</label>
                    <textarea id="damage-manual-reason" name="reason" class="form-control" rows="2" maxlength="500" aria-describedby="damage-reason-help">{{ old('reason') }}</textarea>
                    <p id="damage-reason-help" class="form-text">Wajib jika pemilik stok berbeda dari customer delivery.</p>
                    <button type="submit" class="btn btn-primary">Reservasi Box Terpilih</button>
                </div>
            </form>
            @if($candidates->hasPages())<div class="plan-panel-body">{{ $candidates->links('pagination::bootstrap-5') }}</div>@endif
        @endif
    </section>
@endif
@endsection
