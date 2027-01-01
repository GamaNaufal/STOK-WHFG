<div class="delivery-plan-page">
    <header class="plan-header"><div><span class="plan-eyebrow">Laporan {{ $filters['scope']==='export'?'Ekspor':'Lokal' }}</span><h1>{{ $kinds[$filters['kind']] }}</h1><p>Catatan operasional sesuai lingkup dan filter yang dipilih.</p></div><a data-report-export class="btn btn-outline-primary" href="{{ route('reports.records.export',array_filter($filters,fn($v)=>$v!=='')) }}">Export Excel</a></header>
    @include('operator.reports.scope-nav')
    <div class="row g-3 mb-4"><div class="col-sm-4"><div class="plan-panel-body border rounded bg-white"><span>Pencatatan sesuai filter</span><strong class="d-block fs-3">{{ number_format($totals->records) }}</strong></div></div>@unless($filters['kind']==='fulfillment'&&$filters['scope']==='domestic')<div class="col-sm-4"><div class="plan-panel-body border rounded bg-white"><span>{{ $filters['kind']==='fulfillment'?'Kebutuhan box':'Jumlah box' }}</span><strong class="d-block fs-3">{{ number_format($totals->boxes) }}</strong></div></div>@endunless @unless($filters['kind']==='fulfillment'&&$filters['scope']==='export')<div class="col-sm-4"><div class="plan-panel-body border rounded bg-white"><span>{{ $filters['kind']==='fulfillment'?'Kebutuhan PCS':'Jumlah PCS' }}</span><strong class="d-block fs-3">{{ number_format($totals->pcs) }}</strong></div></div>@endunless</div>
    <section class="plan-panel"><div class="plan-panel-heading"><h2>Filter catatan</h2></div><form data-report-filter-form method="GET" class="plan-panel-body row g-3" action="{{ route('reports.records') }}"><input type="hidden" name="scope" value="{{ $filters['scope'] }}"><input type="hidden" name="kind" value="{{ $filters['kind'] }}">
        @foreach(['start_date'=>'Dari tanggal','end_date'=>'Sampai tanggal','q'=>'Cari referensi / box / lokasi','part_number'=>'Nomor part','warehouse_location'=>'Lokasi'] as $key=>$label)<div class="col-md-4"><label class="form-label" for="record-{{ $key }}">{{ $label }}</label><input class="form-control" id="record-{{ $key }}" name="{{ $key }}" type="{{ str_ends_with($key,'date')?'date':'search' }}" maxlength="100" value="{{ $filters[$key] }}"></div>@endforeach
        @if(in_array($filters['kind'],['shipments','fulfillment','returns']))<div class="col-md-4"><label class="form-label" for="record-customer">Customer</label><input class="form-control" id="record-customer" name="customer_name" maxlength="150" value="{{ $filters['customer_name'] }}"></div>@endif
        <div class="col-md-4">
            <label class="form-label" for="record-user">Operator</label>
            @include('shared.partials.report-operators', ['id' => 'record-user', 'placeholder' => 'Semua operator'])
            @unless($withSupport)
                @include('shared.partials.report-support', [
                    'target' => 'record-user',
                    'supportUrl' => route('reports.records.operators', array_filter($filters, fn ($value) => $value !== '')),
                    'fallbackUrl' => request()->fullUrlWithQuery(['with_support' => 1]).'#record-user',
                    'label' => 'Lihat semua operator',
                    'loadOnOpen' => true,
                ])
            @endunless
        </div>
        <div class="col-md-4"><label class="form-label" for="record-status">Status</label><select class="form-select" id="record-status" name="status"><option value="">Semua status</option>@foreach($statusOptions as $key=>$label)<option value="{{ $key }}" @selected($filters['status']===$key)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit">Terapkan</button><a data-report-reset class="btn btn-outline-secondary" href="{{ route('reports.records',['scope'=>$filters['scope'],'kind'=>$filters['kind']]) }}">Atur ulang</a></div>
    </form></section>
    <p class="plan-help my-3">{{ $periodNote }} Excel memuat seluruh hasil filter, termasuk data di halaman lain. @if($filters['kind']==='fulfillment'||($filters['kind']==='returns'&&$filters['scope']==='export'))Filter part memilih permintaan/transaksi yang memuat part tersebut, angka mencakup seluruh permintaan/transaksi.@endif</p>
    <section class="plan-panel"><div class="plan-panel-heading"><h2>Hasil laporan</h2><span>{{ number_format($rows->total()) }} pencatatan</span></div><div class="plan-table-scroll" role="region" tabindex="0" aria-label="Tabel hasil laporan"><table class="table plan-table"><thead><tr>@foreach($columns as $label)<th scope="col">{{ $label }}</th>@endforeach @if($hasDetail)<th scope="col">Rincian</th>@endif</tr></thead><tbody>
        @forelse($rows as $row)<tr>@foreach($columns as $key=>$label)@php($value=$service->value($row,$key,$filters))<td>@if(in_array($key,['occurred_at','completed_at'])&&$value){{ \Illuminate\Support\Carbon::parse($value)->format($filters['kind']==='fulfillment'&&$key==='occurred_at'?'d/m/Y':'d/m/Y H:i') }}@else{{ $value??'—' }}@endif</td>@endforeach @if($hasDetail)<td><a class="btn btn-sm btn-outline-primary" href="{{ route('reports.records.detail',['record'=>$row->record_id]+array_filter($filters,fn($v)=>$v!=='')) }}">Lihat rincian</a></td>@endif</tr>
        @empty<tr><td colspan="{{ count($columns)+($hasDetail?1:0) }}" class="plan-empty">Belum ada catatan yang sesuai dengan filter ini.</td></tr>@endforelse
    </tbody></table></div><div class="plan-panel-body">{{ $rows->links('pagination::bootstrap-5') }}</div></section>
</div>
