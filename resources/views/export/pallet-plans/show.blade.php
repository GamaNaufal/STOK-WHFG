@extends('shared.layouts.app')
@section('title', 'Hasil Perencanaan Pallet')
@section('styles')<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">@endsection
@section('content')
@include('export.not-full.requirements',['notFullDelivery'=>$delivery])
<div class="delivery-plan-page">
    @include('export.pallet-plans.header')
    <x-delivery-announcement-notes :delivery="$delivery" surface="export_planning" />
    @include('export.delivery-plans.revision-banner')
    @include('export.pallet-plans.stock-allocation-modal')
    <div class="plan-inline-actions mb-3">
        @include('export.pallet-plans.print-all')
        @if($printReady && !$delivery->pendingRevision && auth()->user()->canAccess('export_delivery_print'))
            <a class="btn btn-outline-primary" href="{{ route('export.delivery-plans.print', $delivery) }}" target="_blank" rel="noopener">Cetak rencana delivery</a>
        @endif
        @if(auth()->user()->canAccess('export_fulfillment'))
            @if($planning->status === 'final')<a class="btn btn-primary" href="{{ route('export.fulfillment.show', $delivery) }}">Lihat detail delivery</a>@endif
            @if($confirmation || $pendingReturns)<a class="btn btn-outline-primary" href="{{ route('export.fulfillment.placement-queue', ['delivery' => $delivery->id]) }}">Antrean Penempatan</a>@endif
        @endif
        @if($planning->status !== 'final')<a class="btn btn-primary" href="{{ route('export.pallet-plans.edit', $delivery) }}">{{ $planning->status === 'cancelled' ? 'Susun ulang perencanaan' : 'Lanjutkan perencanaan' }}</a>@endif
        @unless($delivery->pendingRevision)
        @foreach(['reopen' => 'Buka revisi', 'cancel' => 'Batalkan perencanaan'] as $action => $label)
            @if(($action === 'reopen' && $planning->status === 'final' && !$planning->pallets->contains(fn ($pallet) => $pallet->confirmed_at)) || ($action === 'cancel' && $planning->status !== 'cancelled'))
                <form method="POST" action="{{ route('export.pallet-plans.transition', $delivery) }}" class="pallet-transition-form" data-permission="export_pallet_{{ $action }}">@csrf<input type="hidden" name="revision" value="{{ $planning->revision }}"><input type="hidden" name="action" value="{{ $action }}"><button type="button" class="btn btn-outline-secondary pallet-transition" data-action="{{ $action }}">{{ $label }}</button></form>
            @endif
        @endforeach
        @if(auth()->user()->canDeleteExportDeliveryPlan())<a class="btn btn-outline-danger" href="{{ route('export.delivery-plans.show', $delivery) }}#delete-delivery-plan" data-delete-delivery-preview data-preview-url="{{ route('export.delivery-plans.deletion-preview', $delivery) }}">Hapus rencana delivery</a>@endif
        @endunless
    </div>
    @if($pendingReturns)<p class="alert alert-warning" role="status">{{ \App\Services\ExportPalletReturnService::PENDING }}</p>@endif
    <p id="pallet-action-feedback" class="alert alert-warning" role="status" hidden></p>
    @if($palletPrintLinks && !$printReady)<p class="plan-help mb-3">Hanya pallet yang sudah dikonfirmasi yang dicetak. Total mengikuti draft tersimpan.</p>@endif
    <p class="plan-help mb-3">{{ $printReady ? $planning->pallets->count() : count($confirmation) }} dari {{ $planning->pallets->count() }} pallet dikonfirmasi · {{ $planning->reservations->count() }} lokasi direservasi · Revisi {{ $planning->revision }}@if($planning->finalized_at) · Difinalisasi {{ $planning->finalizedBy?->name }} pada {{ $planning->finalized_at->format('d/m/Y H:i') }}@endif</p>
    @if($planning->status === 'cancelled')<p class="alert alert-info">Perencanaan dibatalkan. Pembagian tersimpan sebagai riwayat, seluruh reservasi lokasi sudah dilepas.</p>@endif
    @include('export.pallet-plans.summary')
    @foreach($planning->pallets as $pallet)
        @php($actions = $confirmation[$pallet->id] ?? [])
        <section class="plan-panel">
            <div class="plan-panel-heading pallet-section-heading">
                <h2 class="pallet-number"><i class="bi bi-box-seam" aria-hidden="true"></i> Pallet {{ $pallet->position }}</h2>
                <div class="plan-inline-actions">
                    @if($actions || $printReady)<span class="text-success fw-semibold">Dikonfirmasi</span>@endif
                    <strong>Lokasi {{ $pallet->location_code ?? 'belum ditentukan' }}</strong>
                    <x-export-pallet-load :boxes="$pallet->items->sum('box_quantity')" />
                    @isset($palletPrintLinks[$pallet->id])
                        <a class="btn btn-sm btn-outline-primary" href="{{ $palletPrintLinks[$pallet->id]['url'] }}" target="_blank" rel="noopener"
                            data-bs-toggle="modal" data-bs-target="#pallet-print-modal" data-print-number="{{ $palletPrintLinks[$pallet->id]['number'] }}"
                            aria-label="Cetak pallet {{ $pallet->position }}">Cetak pallet</a>
                    @endisset
                    @if(!empty($actions['unconfirm']))
                        <form method="POST" action="{{ $actions['unconfirm'] }}">
                            @csrf
                            <input type="hidden" name="revision" value="{{ $planning->revision }}">
                            <button type="button" class="btn btn-sm btn-outline-secondary pallet-unconfirm-action" data-position="{{ $pallet->position }}" data-verifying="{{ (int) $actions['verifying'] }}">Batalkan konfirmasi</button>
                        </form>
                    @endif
                    @if(!empty($actions['revise']))
                        <form method="POST" action="{{ $actions['revise'] }}">@csrf
                            <input type="hidden" name="revision" value="{{ $planning->revision }}">
                            <button type="submit" class="btn btn-sm btn-outline-secondary pallet-revise-action" data-verifying="{{ (int) $actions['verifying'] }}">Revisi Pallet</button>
                        </form>
                    @endif
                </div>
            </div>
            <div class="plan-table-scroll" tabindex="0" role="region" aria-label="Isi pallet {{ $pallet->position }}"><table class="table plan-table"><thead><tr><th>Nomor part</th><th>Jumlah box</th><th>PCS / box</th></tr></thead><tbody>@forelse($pallet->items as $item)<tr><th scope="row">{{ $item->part_number }}</th><td>{{ number_format($item->box_quantity, 0, ',', '.') }}</td><td>{{ number_format($item->pcs_per_box, 0, ',', '.') }}</td></tr>@empty<tr><td colspan="3">Pallet belum diisi.</td></tr>@endforelse</tbody></table></div>
        </section>
    @endforeach
</div>
@if($palletPrintLinks) @include('export.pallet-plans.print-modal') @endif
@endsection
@section('scripts')
<script>
function showPalletBlock(button, action, revising = false) {
    const pendingReturns = revising && @json($pendingReturns);
    if (!pendingReturns && button.dataset.verifying !== '1') return false;
    const feedback = document.getElementById('pallet-action-feedback');
    feedback.textContent = pendingReturns ? @json(\App\Services\ExportPalletReturnService::PENDING)
        : 'Tidak dapat ' + action + ' karena verifikasi box sedang berjalan. Selesaikan penempatan atau batalkan verifikasi.';
    feedback.hidden = false;
    feedback.scrollIntoView({block: 'nearest'});
    return true;
}
document.querySelectorAll('.pallet-revise-action').forEach(button => button.addEventListener('click', event => {
    if (showPalletBlock(button, 'merevisi pallet', true)) event.preventDefault();
}));
document.querySelectorAll('.pallet-transition').forEach(button=>button.addEventListener('click',()=>{
    const cancel=button.dataset.action==='cancel';
    WarehouseAlert.confirm({title:cancel?'Batalkan perencanaan pallet?':'Buka revisi perencanaan?',
        message:cancel?'Pembagian tetap tersimpan sebagai riwayat. Seluruh reservasi lokasi akan dilepas.':'Perencanaan kembali menjadi draft. Reservasi lokasi tetap ditahan untuk rencana ini.',
        confirmText:cancel?'Batalkan perencanaan':'Buka revisi',onConfirm:()=>button.closest('form').submit()});
}));
document.querySelectorAll('.pallet-unconfirm-action').forEach(button => button.addEventListener('click', () => {
    if (showPalletBlock(button, 'membatalkan konfirmasi')) return;
    WarehouseAlert.confirm({
        title: 'Batalkan konfirmasi Pallet ' + button.dataset.position + '?',
        message: 'Reservasi box di sumber akan dilepas. Box yang sudah ditempatkan akan masuk antrean pengembalian.',
        confirmText: 'Batalkan konfirmasi',
        onConfirm: () => button.form.requestSubmit(),
    });
}));
</script>
@vite('resources/js/export-pallet-planning.js')
<script src="{{ asset('js/pages/export-delivery-delete.js') }}?v={{ filemtime(public_path('js/pages/export-delivery-delete.js')) }}"></script>
@endsection
