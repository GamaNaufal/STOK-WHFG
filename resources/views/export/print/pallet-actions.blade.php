@php
    $physicalTarget = $physicalTarget ?? null;
    $plannedTarget = $plannedTarget ?? null;
    $printKind = $physicalTarget ? 'physical' : 'planned';
    $printParameters = $physicalTarget ? ['physical' => $physicalTarget->id]
        : ['deliveryPlan' => $deliveryTarget->id, 'pallet' => $plannedTarget->id];
@endphp
@if(auth()->user()->canAccessRoute('export.pallet-print.'.$printKind.'.details'))
    <div class="plan-inline-actions pallet-print-actions">
        <a class="btn btn-sm btn-outline-primary" href="{{ route('export.pallet-print.'.$printKind.'.details', $printParameters) }}" target="_blank" rel="noopener">Cetak Rincian Pallet</a>
        <a class="btn btn-sm btn-outline-primary" href="{{ route('export.pallet-print.'.$printKind.'.label', $printParameters) }}" target="_blank" rel="noopener">Cetak Label</a>
    </div>
@endif
