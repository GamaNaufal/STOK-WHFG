@php
    $nfNeeds = $notFullDelivery->items->filter(fn ($item) => $item->not_full_pcs > 0);
    $nfPending = \App\Models\ExportNotFullRequest::pending()->where('export_delivery_plan_id', $notFullDelivery->id)->count();
    $canSubmitNotFull = app(\App\Services\ExportNotFullService::class)->canSubmit(auth()->user());
@endphp
@if($nfNeeds->isNotEmpty() || $nfPending)
    <section class="plan-panel">
        <div class="plan-panel-body">
            <h2>Box Not Full</h2>
            @if($nfPending)
                <p class="text-warning-emphasis" role="status">{{ $nfPending }} pengajuan menunggu persetujuan. Picking dan konfirmasi siap RD tertahan.</p>
            @endif
            @if($nfNeeds->isNotEmpty())
                <ul>
                    @foreach($nfNeeds as $item)
                        <li>{{ $item->part_number }} · {{ \App\Services\ExportBoxRequirements::notFullLabel($item) }}</li>
                    @endforeach
                </ul>
            @endif
            @if($canSubmitNotFull && $notFullDelivery->status === 'draft')
                <a class="btn btn-outline-primary btn-sm" href="{{ route('box-not-full.create', ['scope' => 'export', 'delivery_id' => $notFullDelivery->id]) }}">Ajukan Box Not Full</a>
            @endif
        </div>
    </section>
@endif
