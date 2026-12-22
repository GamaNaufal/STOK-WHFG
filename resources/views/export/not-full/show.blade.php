@extends('shared.layouts.app')
@section('title', 'Rincian Box Not Full Ekspor')
@section('styles')<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">@endsection
@section('content')
<div class="delivery-plan-page">
    @include('shared.not-full-feedback')
    <a class="plan-back" href="{{ route($canSubmit && !$canDecide ? 'box-not-full.create' : 'box-not-full.approvals', ['scope' => 'export']) }}">Box Not Full Ekspor</a>
    <header class="plan-header">
        <div>
            <h1>{{ $record->part_number }} · {{ $record->pcs_quantity }} PCS</h1>
            <p>{{ $record->delivery->plan_code }} · {{ $record->preparation['customer_name'] ?? $record->delivery->customer_name }}</p>
            <p><strong>{{ $record->status_label }}</strong></p>
        </div>
    </header>
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <section class="plan-panel">
        <div class="plan-panel-body">
            <h2>Rincian pengajuan</h2>
            <dl class="row mb-0">
                <dt class="col-sm-4">ID Box</dt>
                <dd class="col-sm-8">{{ $record->box_number ?? ($record->preparation['box_number'] ?? $record->stockBox?->box_number ?? '—') }}</dd>
                <dt class="col-sm-4">Kapasitas standar</dt><dd class="col-sm-8">{{ $record->fixed_qty }} PCS/box</dd>
                <dt class="col-sm-4">Pallet tujuan</dt>
                <dd class="col-sm-8">@if(isset($record->preparation['pallet_number']))Pallet {{ $record->preparation['pallet_number'] }} · {{ $record->preparation['location_code'] }}@else — @endif</dd>
                <dt class="col-sm-4">Jenis</dt><dd class="col-sm-8">{{ $record->request_type_label }}</dd>
                <dt class="col-sm-4">Diajukan oleh</dt><dd class="col-sm-8">{{ $record->requester?->name }} · {{ $record->created_at->format('d/m/Y H:i') }}</dd>
                @if($record->notes)
                    <dt class="col-sm-4">Alasan</dt><dd class="col-sm-8">{{ $record->notes }}</dd>
                @endif
                @if($record->approver)
                    <dt class="col-sm-4">Diproses oleh</dt><dd class="col-sm-8">{{ $record->approver->name }} · {{ $record->approved_at?->format('d/m/Y H:i') }}</dd>
                @endif
                @if($record->decision_notes)
                    <dt class="col-sm-4">Catatan keputusan</dt><dd class="col-sm-8">{{ $record->decision_notes }}</dd>
                @endif
            </dl>
        </div>
    </section>
    @if($canDecide && $record->status === 'pending')
        <section class="plan-panel mt-3">
            <div class="plan-panel-body">
                <h2>Keputusan</h2>
                <p>{{ $record->request_type === 'additional' ? 'Persetujuan menambah '.$record->pcs_quantity.' PCS dan satu box pada RD serta pallet tujuan.' : 'Persetujuan mengisi satu alokasi Box Not Full pada pallet tujuan.' }}</p>
                <form method="POST" action="{{ route('box-not-full.export.approve', $record) }}" class="mb-4">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $record->revision }}">
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="nf-confirm" name="physical_confirmed" value="1" required>
                        <label class="form-check-label" for="nf-confirm">Saya memastikan ID Box dan PCS sesuai, serta box sudah berada di pallet tujuan.</label>
                    </div>
                    <button class="btn btn-primary" type="submit">Setujui dan catat penempatan</button>
                </form>
                <form method="POST" action="{{ route('box-not-full.export.reject', $record) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $record->revision }}">
                    <label for="nf-reject" class="form-label">Alasan penolakan</label>
                    <textarea id="nf-reject" name="reason" class="form-control mb-3" rows="2" minlength="3" maxlength="1000" required>{{ old('reason') }}</textarea>
                    <button class="btn btn-outline-danger" type="submit">Tolak pengajuan</button>
                </form>
            </div>
        </section>
    @endif
</div>
@endsection
