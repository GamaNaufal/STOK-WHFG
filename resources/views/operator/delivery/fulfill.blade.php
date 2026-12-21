@extends('shared.layouts.app')

@section('title', 'Penuhi Pesanan Pengiriman')

@section('content')
<!-- Page Header Component -->
<x-page-header 
    title="Penuhi Pesanan #{{ $order->id }}" 
    icon="bi-box-seam"
    subtitle="Pelanggan: {{ $order->customer_name }} | Tanggal: {{ $order->delivery_date->format('d M Y') }}"
>
    <a href="{{ route('delivery.index') }}" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left"></i> Kembali ke Dashboard
    </a>
</x-page-header>
<x-delivery-announcement-notes :delivery="$order" surface="local_fulfill" />

<div class="row">
    <div class="col-12">
        <x-card title="Barang untuk Diambil">
            <div class="table-responsive" tabindex="0" role="region" aria-label="Tabel data, geser untuk melihat kolom lainnya">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Nomor Part</th>
                            <th class="text-center">Dibutuhkan</th>
                            <th class="text-center">Terpenuhi</th>
                            <th class="text-center">Sisa</th>
                            <th class="text-end pe-3">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td colspan="5" class="ps-3 text-muted text-center py-4">
                                <i class="bi bi-info-circle me-2"></i>
                                <small>Barang dilacak melalui sesi pengambilan. Gunakan sistem pengambilan untuk memenuhi pesanan ini.</small>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-card>
    </div>
</div>
@endsection
