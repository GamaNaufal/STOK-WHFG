@extends('shared.layouts.app')
@section('title', $approval ? 'Approval Box Not Full Ekspor' : 'Pengajuan Box Not Full Ekspor')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
@unless($approval)
    <link rel="stylesheet" href="{{ asset('css/pages/warehouse-scope-switch.css') }}?v={{ filemtime(public_path('css/pages/warehouse-scope-switch.css')) }}">
@endunless
@endsection
@section('content')
<div class="delivery-plan-page">
    @include('shared.not-full-feedback')
    <header class="plan-header">
        <div><h1>{{ $approval ? 'Approval Box Not Full Ekspor' : 'Pengajuan Box Not Full Ekspor' }}</h1></div>
    </header>
    @include('shared.not-full-scope', ['approval' => $approval])
    @if($errors->any())
        <div class="alert alert-danger mt-3" role="alert">
            <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @unless($approval)
        <section class="plan-panel mt-3">
            <div class="plan-panel-body">
                <h2>Ajukan Box Not Full</h2>
                <p>Ajukan satu box yang sudah dikemas. Pilih RD dan pallet yang sudah dikonfirmasi.</p>
                <form method="GET" action="{{ route('box-not-full.create') }}" class="row g-2 align-items-end mb-3">
                    <input type="hidden" name="scope" value="export">
                    <div class="col-md-8">
                        <label for="nf-delivery" class="form-label">Rencana delivery (RD)</label>
                        <select data-search-select name="delivery_id" id="nf-delivery" class="form-select" required @disabled($deliveries->isEmpty())>
                            <option value="">Pilih RD</option>
                            @foreach($deliveries as $option)
                                <option value="{{ $option->id }}" @selected($delivery?->id === $option->id)>
                                    {{ $option->plan_code }} · {{ $option->customer_name }} · {{ $option->delivery_deadline->format('d/m/Y') }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-auto"><button type="submit" class="btn btn-outline-primary" @disabled($deliveries->isEmpty())>Tampilkan pallet</button></div>
                </form>
                @if($deliveries->isEmpty())
                    <p class="text-muted mb-0">Belum ada RD dengan pallet terkonfirmasi yang tersedia.</p>
                @elseif($delivery)
                    @include('export.not-full.form')
                @endif
            </div>
        </section>
    @endunless

    <section class="plan-panel mt-3">
        <div class="plan-panel-body pb-0"><h2>{{ $approval ? 'Pengajuan dan riwayat keputusan' : 'Riwayat pengajuan' }}</h2></div>
        <div class="plan-table-scroll" tabindex="0" role="region" aria-label="Pengajuan Box Not Full Ekspor">
            <table class="table plan-table">
                <thead><tr><th>ID Box / part</th><th>RD / customer</th><th>Pallet tujuan</th><th>Jenis</th><th>Status</th><th>Aksi</th></tr></thead>
                <tbody>
                @forelse($requests as $record)
                    <tr>
                        <th scope="row">{{ $record->box_number ?? ($record->preparation['box_number'] ?? '—') }}
                            <small>{{ $record->part_number }} · {{ $record->pcs_quantity }} PCS</small>
                        </th>
                        <td>{{ $record->delivery->plan_code }}<small>{{ $record->delivery->customer_name }}</small></td>
                        <td>
                            @if(isset($record->preparation['pallet_number']))
                                Pallet {{ $record->preparation['pallet_number'] }}<small>{{ $record->preparation['location_code'] }}</small>
                            @else
                                —
                            @endif
                        </td>
                        <td>{{ $record->request_type_label }}</td>
                        <td>{{ $record->status_label }}</td>
                        <td><a class="btn btn-outline-primary btn-sm" href="{{ route('box-not-full.export.show', $record) }}">{{ $approval && $record->status === 'pending' ? 'Tinjau' : 'Lihat detail' }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6">Belum ada pengajuan Box Not Full Ekspor.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($requests->hasPages())<div class="p-3">{{ $requests->links('pagination::bootstrap-5') }}</div>@endif
    </section>
</div>
@endsection
