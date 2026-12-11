@extends('shared.layouts.app')
@section('title', 'Master Customer Ekspor')
@section('styles')<link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">@endsection
@section('content')
@php($canManage = auth()->user()->canAccess('export_customers_manage'))
<div class="delivery-plan-page">
    <header class="plan-header">
        <div>
            <span class="plan-eyebrow">Master Data Ekspor</span>
            <h1>Master Customer</h1>
            <p>Identitas bersama untuk penerimaan box, reservasi stok dan rencana delivery Ekspor.</p>
        </div>
        @if($ready && $canManage && !$archived)
            <a class="btn btn-primary" href="{{ route('export.customers.create') }}">Tambah Customer</a>
        @endif
    </header>
    @if(!$ready)
        <div class="alert alert-info">Master customer belum tersedia. Stok dan delivery existing tetap mengikuti aturan sebelumnya.</div>
    @else
        @if($errors->any())
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0">
                    @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif
        <nav class="plan-inline-actions mb-3" aria-label="Tampilan Master Customer">
            <a class="btn btn-outline-primary {{ $archived ? '' : 'is-selected' }}"
                href="{{ route('export.customers.index') }}" @if(!$archived) aria-current="page" @endif>Daftar Customer</a>
            <a class="btn btn-outline-primary {{ $archived ? 'is-selected' : '' }}"
                href="{{ route('export.customers.index', ['status' => 'archived']) }}" @if($archived) aria-current="page" @endif>Customer Terarsip</a>
        </nav>
        <section class="plan-panel" aria-label="{{ $archived ? 'Customer Terarsip' : 'Daftar Customer' }}">
            <div class="plan-panel-body">
                <form method="GET" action="{{ route('export.customers.index') }}">
                    @if($archived)<input type="hidden" name="status" value="archived">@endif
                    <label for="customer-search" class="form-label">Cari Nama, Kode, atau Alias</label>
                    <div class="d-flex gap-2">
                        <input id="customer-search" name="q" class="form-control" value="{{ $q }}" maxlength="100">
                        <button class="btn btn-outline-primary">Cari</button>
                    </div>
                </form>
            </div>
            <div class="plan-table-scroll" role="region" tabindex="0" aria-label="Tabel Master Customer">
                <table class="table plan-table">
                    <thead>
                        <tr>
                            <th scope="col">Kode</th><th scope="col">Nama Customer</th><th scope="col">Alias Excel</th><th scope="col">Alamat Gudang</th><th scope="col">Status</th>
                            @if($canManage)<th scope="col">Aksi</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($customers as $customer)
                            <tr>
                                <td>{{ $customer->code }}</td>
                                <th scope="row">{{ $customer->name }}</th>
                                <td>{{ $customer->aliases->where('kind', 'alias')->pluck('label')->join(', ') ?: 'Belum ada alias tambahan' }}</td>
                                <td>
                                    @if($address = $customer->warehouse_address)
                                        <div class="text-break">{{ $address['line_1'] }}</div>
                                        <small class="text-body-secondary">{{ implode(', ', array_filter([$address['city'] ?? null, $address['region'] ?? null, $countries[$address['country']]['name'] ?? $address['country']])) }}</small>
                                    @else
                                        <span class="text-warning-emphasis">Alamat belum lengkap</span>
                                    @endif
                                </td>
                                <td>{{ $archived ? 'Terarsip' : ($customer->is_active ? 'Aktif' : 'Nonaktif') }}</td>
                                @if($canManage)
                                    <td>
                                        @if($archived)
                                            <form method="POST" action="{{ route('export.customers.restore', $customer) }}">
                                                @csrf @method('PATCH')
                                                <input type="hidden" name="revision" value="{{ $customer->revision }}">
                                                <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Aktifkan Kembali</button>
                                            </form>
                                        @else
                                            <div class="plan-inline-actions flex-nowrap">
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('export.customers.edit', $customer) }}">Ubah</a>
                                                <form method="POST" action="{{ route('export.customers.destroy', $customer) }}">
                                                    @csrf @method('DELETE')
                                                    <input type="hidden" name="revision" value="{{ $customer->revision }}">
                                                    <button class="btn btn-sm btn-outline-danger" type="button" data-archive-customer="{{ $customer->name }}">Hapus</button>
                                                </form>
                                            </div>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canManage ? 6 : 5 }}" class="plan-empty">{{ $archived ? 'Tidak ada customer terarsip yang cocok.' : 'Belum ada customer yang cocok.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="plan-panel-body">
                {{ $customers->links('pagination::bootstrap-5') }}
                @if($archived && $canManage)
                    <p class="plan-help">Aktifkan kembali customer agar dapat dipilih untuk transaksi baru.</p>
                @elseif(!$archived)
                    <p class="plan-help">Nama dan alias dicocokkan secara pasti. Nama yang mirip perlu diperiksa.</p>
                @endif
            </div>
        </section>
    @endif
</div>
@endsection

@section('scripts')
<script>
    document.querySelectorAll('[data-archive-customer]').forEach(button => {
        button.addEventListener('click', async () => {
            const result = await Swal.fire({
                titleText: 'Arsipkan Customer?',
                text: `${button.dataset.archiveCustomer} akan disembunyikan dari pilihan transaksi baru. Riwayat tetap tersedia.`,
                icon: 'warning',
                showCancelButton: true,
                focusCancel: true,
                reverseButtons: true,
                confirmButtonText: 'Ya, Arsipkan',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#b52e3c',
            });
            if (result.isConfirmed) {
                button.disabled = true;
                button.form.requestSubmit();
            }
        });
    });
</script>
@endsection
