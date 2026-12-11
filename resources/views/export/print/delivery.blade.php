@extends('export.print.layout')
@section('title', 'Rencana delivery '.($delivery->plan_code ?? 'RD-'.$delivery->id))
@section('print-help', 'A4 portrait')
@section('content')
    <header class="delivery-print-customer">
        <span>Customer</span>
        <div>
            <h1>{{ $delivery->customer_name }}</h1>
            @if($addressLines)
                <address>@foreach($addressLines as $line)<div>{{ $line }}</div>@endforeach</address>
            @endif
        </div>
    </header>

    <table class="delivery-print-table" aria-label="Rincian part rencana delivery">
        <colgroup><col class="delivery-print-part"><col class="delivery-print-box"><col class="delivery-print-pcs"></colgroup>
        <thead>
            <tr><th scope="col">Part No.</th><th scope="col" class="number">Qty Box</th><th scope="col" class="number">Qty Export</th></tr>
        </thead>
        <tbody>
            @foreach($delivery->items as $item)
                <tr>
                    <th scope="row">
                        {{ $item->document_part_number ?? $item->part_number }}
                        @if($item->document_part_number && $item->document_part_number !== $item->part_number)
                            <small>Label / scan: {{ $item->part_number }}</small>
                        @endif
                        @if($item->not_full_pcs)
                            <small>Termasuk {{ \App\Services\ExportBoxRequirements::notFullLabel($item) }}</small>
                        @endif
                    </th>
                    <td class="number">{{ $item->box_quantity }}</td>
                    <td class="number">{{ $item->pcs_quantity }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <x-delivery-announcement-notes :delivery="$delivery" surface="export_print_delivery" print />

    <footer class="delivery-print-footer">
        <div class="pallet-label-approval">
            <div class="delivery-print-date"><span>Delivery Date</span> <strong>{{ $delivery->delivery_deadline->format('d-M-y') }}</strong></div>
            @include('export.print.pallet-signatures')
        </div>
        <p class="delivery-print-origin">MADE IN INDONESIA</p>
    </footer>
@endsection
