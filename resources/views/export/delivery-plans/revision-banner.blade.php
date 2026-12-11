@if($delivery->pendingRevision)
    <div class="alert alert-warning d-flex align-items-center flex-wrap gap-2" role="status">
        <span><strong>Menunggu Penyesuaian.</strong> Pallet yang terdampak menunggu tindak lanjut gudang.</span>
        @if(auth()->user()->canAccess('export_delivery_edit') || auth()->user()->canAccess('export_fulfillment_revise'))
            <a class="btn btn-outline-primary btn-sm" href="{{ route('export.delivery-plans.revision', $delivery) }}">Tinjau Penyesuaian</a>
        @endif
    </div>
@endif
