<section class="{{ ($inModal ?? false) ? 'receiving-box-detail' : 'plan-panel' }}" id="receiving-instruction" aria-labelledby="receiving-instruction-title"><div class="{{ ($inModal ?? false) ? 'visually-hidden' : 'plan-panel-heading' }}"><h2 id="receiving-instruction-title">Instruksi penempatan</h2></div><div class="{{ ($inModal ?? false) ? '' : 'plan-panel-body' }}">
    @if($selected)
        @php
            $commitment = $selected->fulfillment;
            $planned = $commitment?->plannedItem->pallet;
            $delivery = $planned?->palletPlan->deliveryPlan;
            $needsPlacement = $selected->state === 'received' || ($commitment && !$commitment->placed_at);
            $canMoveSpare = $selected->state === 'stored' && !$commitment;
            $waitingForReview = $commitment?->awaitsQueueAcknowledgment() ?? false;
            $deliveryPlacement = $needsPlacement && $commitment?->allocationNotice?->automatic_preparation;
            $needsPicking = $needsPlacement && $selected->current_pallet_id && ($commitment?->requires_scan ?? $commitment?->picking_required) && !$commitment?->picking_ready;
            $requiredSpare = $sparePlacementRule['required'] ?? false;
        @endphp
        <div class="receiving-box-heading"><div><span class="plan-eyebrow">Box ekspor</span><h3>{{ $selected->box_number }}</h3><p>{{ $selected->part_number }} · {{ number_format($selected->pcs_quantity, 0, ',', '.') }} PCS</p></div><div>@include(($stockContext ?? false) ? 'export.stock.box-status' : 'export.receiving.box-status', ['box' => $selected])</div></div>
        @if($selected->currentPallet)<p class="plan-help mb-3">Posisi saat ini: {{ $selected->currentPallet->display_name }} · lokasi {{ $selected->currentPallet->location_code }}.</p>@endif
        @if($commitment && $needsPlacement)
            <div class="receiving-target"><span>Letakkan box ke</span><strong>Pallet {{ $planned->position }} · {{ $planned->location_code }}</strong><p>{{ $delivery?->plan_code ?? 'Rencana delivery' }} · {{ $delivery?->customer_name }}@if($delivery) · Tenggat {{ $delivery->delivery_deadline->format('d/m/Y') }}@endif</p></div>
            @if($selectedLoad ?? null)<div class="mb-3"><p class="plan-help mb-2">Isi pallet {{ $selectedLoad['current'] }} box + {{ $selectedLoad['incoming'] }} box masuk. Total setelah penempatan:</p><x-export-pallet-load :boxes="$selectedLoad['total']" /></div>@endif
            <p class="plan-help mb-3">Tujuan sudah direservasi. Konfirmasikan setelah box benar-benar berada di lokasi ini.</p>
        @elseif($needsPlacement)
            @if($requiredSpare)
                <div class="receiving-target"><span>Tujuan wajib</span><strong>{{ $sparePlacementRule['number'] }} · {{ $sparePlacementRule['location'] }}</strong><p>Seluruh {{ $sparePlacementRule['quantity'] }} box part ini pada penerimaan masih muat. Wajib memakai pallet sebelumnya, tujuan tidak dapat diganti.</p></div>
            @else
                <p class="plan-help mb-3">Box ini belum memiliki reservasi kebutuhan. Pilih lokasi kosong atau pallet ekspor yang sudah ada untuk stok cadangan.</p>
            @endif
        @else
            <p class="receiving-complete">Penempatan sudah dikonfirmasi.</p>
        @endif
        @if($waitingForReview)<p class="alert alert-info">Tinjau hasil stok FIFO dan klik Oke sebelum penempatan.@if(auth()->user()->canAccess('export_pallet_plans')) <a href="{{ route('export.pallet-plans.show', $delivery) }}">Buka tinjauan perencanaan</a>.@endif</p>@endif
        @if($deliveryPlacement)
            <p class="alert alert-info">Box ini dialokasikan ke pallet delivery. @if($delivery && auth()->user()->canAccess('export_fulfillment'))<a href="{{ route('export.fulfillment.placement-queue', ['delivery' => $delivery->id]) }}">Buka Antrean Penempatan</a>@endif</p>
        @elseif($needsPicking && !$waitingForReview)
            <p class="alert alert-warning">ID Box ini wajib diverifikasi sebelum penempatan.@if(auth()->user()->canAccessRoute('export.receiving.picking.show')) <a href="{{ route('export.receiving.picking.show', ['pallet'=>$planned->id]) }}">Buka verifikasi pengambilan</a>.@endif</p>
        @endif
        @if(($needsPlacement || $canMoveSpare) && !$deliveryPlacement && !$waitingForReview && !$needsPicking && auth()->user()->canAccessRoute('export.receiving.place'))
            @if($canMoveSpare)<details class="receiving-relocate"><summary>Ubah penempatan stok cadangan</summary>@endif
            <form method="POST" action="{{ route('export.receiving.place', $selected) }}" id="export-place-form">
                @csrf<input type="hidden" name="revision" value="{{ $selected->revision }}"><input type="hidden" name="request_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                @unless($commitment)
                    <label class="form-label" for="receiving-destination">Penempatan stok cadangan</label><select data-search-select class="form-select mb-3" id="receiving-destination" name="destination" required data-pallet-load-select data-incoming-count="1"><option value="" @disabled($requiredSpare)>Pilih lokasi atau pallet ekspor</option>@include('export.receiving.destination-options', ['excludePalletId' => $selected->current_pallet_id, 'selectedDestination' => $requiredSpare ? $sparePlacementRule['destination'] : null, 'requiredDestination' => $requiredSpare ? $sparePlacementRule['destination'] : null])</select>
                    @unless($requiredSpare) @include('export.receiving.box-limit-field', ['named' => true]) @endunless
                    @include('export.receiving.destination-load')
                @endunless
                <button class="btn btn-primary w-100" type="submit" id="confirm-placement">Konfirmasi box sudah ditempatkan</button>
            </form>
            @if($canMoveSpare)</details>@endif
        @endif
        @if($delivery && auth()->user()->canAccess('export_fulfillment'))<a class="plan-back mt-3 mb-0" href="{{ route('export.fulfillment.show', $delivery) }}">Lihat detail delivery</a>@endif
    @else
        <div class="receiving-empty"><i class="bi bi-upc-scan" aria-hidden="true"></i><strong>Mulai dengan scan box</strong></div>
    @endif
</div></section>
