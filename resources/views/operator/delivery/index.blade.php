@extends('shared.layouts.app')

@section('styles')
    <style>
        .delivery-page {
            background: linear-gradient(135deg, #f5f7fa 0%, #e8eef5 100%);
            min-height: 100vh;
        }

        .page-header {
            margin-bottom: 2rem;
            padding-top: 1rem;
            padding-bottom: 0.5rem;
        }

        @media (min-width: 992px) {
            .page-header {
                margin-bottom: 3rem;
                padding-top: 1.5rem;
            }
        }

        .page-header h1 {
            color: #1f2937;
            font-weight: 700;
            margin-bottom: 0.5rem;
            font-size: 1.875rem;
        }

        .page-header p {
            color: #6b7280;
            font-size: 0.95rem;
            margin: 0;
        }

        /* Section Cards */
        .section-card {
            background: white;
            border-radius: 12px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            border: none;
            margin-bottom: 2.5rem;
            overflow: hidden;
        }

        .section-header {
            background: linear-gradient(135deg, #0C7779 0%, #005461 100%);
            color: white;
            padding: 1.5rem 1.75rem;
            display: flex;
            align-items: center;
            gap: 0.875rem;
            border-bottom: 3px solid rgba(255, 255, 255, 0.1);
        }

        .section-header h5 {
            margin: 0;
            font-weight: 700;
            font-size: 1.15rem;
            letter-spacing: 0.3px;
        }

        .section-header i {
            font-size: 1.4rem;
            opacity: 0.95;
        }

        /* Tables */
        .modern-table {
            margin-bottom: 0;
        }

        .modern-table thead {
            background: #f0f8f7;
            border-bottom: 2px solid #b3e5db;
        }

        .modern-table thead th {
            color: #0C7779;
            font-weight: 700;
            padding: 0.85rem 1rem;
            border: none;
            white-space: nowrap;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.8px;
        }

        @media (max-width: 992px) {
            .section-header {
                padding: 1rem 1.25rem;
                flex-wrap: wrap;
            }

            .modern-table thead {
                display: none;
            }

            .modern-table tbody tr {
                display: block;
                border-bottom: 1px solid #e5e7eb;
                padding: 0.75rem 0.5rem;
            }

            .modern-table tbody td {
                display: flex;
                justify-content: space-between;
                gap: 1rem;
                padding: 0.35rem 0.5rem;
                border: none;
                white-space: normal;
                width: 100% !important;
                text-align: left !important;
            }

            .part-item {
                flex-wrap: wrap;
            }

            .part-qty {
                margin-top: 0.25rem;
            }

            .action-buttons {
                justify-content: flex-start;
                flex-wrap: wrap;
            }
        }

        .modern-table tbody tr {
            border-bottom: 1px solid #e9ecef;
            transition: background 0.2s ease;
        }

        .modern-table tbody tr:hover {
            background: #f8fffe;
        }

        .modern-table tbody td {
            padding: 0.6rem 0.85rem;
            vertical-align: middle;
            font-size: 0.9rem;
        }

        .modern-table tbody td:first-child {
            font-weight: 700;
            color: #1f2937;
            width: 10%;
        }

        .modern-table tbody td:nth-child(2) {
            font-weight: 600;
            color: #374151;
            width: 12%;
        }

        .modern-table tbody td:nth-child(3) {
            width: 40%;
        }

        .modern-table tbody td:nth-child(4) {
            width: 15%;
            text-align: center;
        }

        .modern-table tbody td:nth-child(5) {
            text-align: left;
            padding-left: 1.5rem;
            width: 23%;
        }

        .modern-table .badge {
            padding: 0.5rem 0.875rem;
            border-radius: 6px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        /* Badges */
        .badge-overdue {
            background: #fee2e2;
            color: #991b1b;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
        }

        .badge-today {
            background: #fef3c7;
            color: #92400e;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
        }

        .badge-pending {
            background: #dcfce7;
            color: #166534;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
        }

        .badge-status {
            background: #dbeafe;
            color: #1e40af;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
        }

        .part-item {
            display: flex;
            justify-content: space-between;
            padding: 0.4rem 0;
            border-bottom: 1px solid #e9ecef;
            font-size: 0.85rem;
            align-items: center;
        }

        .part-item:last-child {
            border-bottom: none;
        }

        .part-name {
            font-weight: 700;
            color: #1f2937;
            flex: 1;
        }

        .part-qty {
            font-weight: 700;
            min-width: 80px;
            text-align: right;
        }

        .part-qty.ok {
            color: #059669;
        }

        .part-qty.warning {
            color: #dc2626;
        }

        /* Action Buttons */
        .action-buttons {
            display: flex;
            gap: 0.5rem;
            justify-content: flex-start;
            align-items: center;
            flex-wrap: wrap;
        }

        .btn-process {
            background: linear-gradient(135deg, #0C7779 0%, #005461 100%);
            color: white;
            border: none;
            padding: 0.4rem 0.8rem;
            border-radius: 5px;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            flex: 1;
            justify-content: center;
        }

        .btn-process:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(12, 119, 121, 0.3);
            color: white;
        }

        .btn-insufficient {
            background: #f3f4f6;
            color: #52636e;
            border: 1px solid #e5e7eb;
            padding: 0.4rem 0.8rem;
            border-radius: 5px;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: not-allowed;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            flex: 1;
            justify-content: center;
        }

        .btn-completed {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
            padding: 0.4rem 0.8rem;
            border-radius: 5px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            flex: 1;
            justify-content: center;
        }

        .btn-delete {
            background: #fee2e2;
            color: #dc2626;
            border: 1px solid #fecaca;
            padding: 0.4rem 0.5rem;
            border-radius: 5px;
            font-size: 0.8rem;
            cursor: pointer;
            transition: all 0.2s ease;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 30px;
            height: 30px;
            flex-shrink: 0;
        }

        .btn-delete:hover {
            background: #dc2626;
            color: white;
            border-color: #dc2626;
        }

        .btn-split {
            background: #f59e0b;
            color: white;
            border: none;
            padding: 0.4rem 0.75rem;
            border-radius: 5px;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            white-space: nowrap;
        }

        .btn-split:hover {
            background: #d97706;
            color: white;
        }

        .btn-restore {
            background: #0ea5e9;
            color: white;
            border: none;
            padding: 0.4rem 0.75rem;
            border-radius: 5px;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            white-space: nowrap;
        }

        .btn-restore:hover {
            background: #0284c7;
            color: white;
        }

        .btn-redo {
            background: #fbbf24;
            color: #92400e;
            border: none;
            padding: 0.5rem 1rem;
            border-radius: 6px;
            font-size: 0.85rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .btn-redo:hover:not(:disabled) {
            background: #f59e0b;
            color: white;
        }

        .btn-redo:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        /* Empty State */
        .empty-state {
            padding: 3rem 2rem;
            text-align: center;
            color: #52636e;
        }

        .empty-state i {
            font-size: 3rem;
            color: #10b981;
            margin-bottom: 1rem;
            display: block;
        }

        .empty-state h5 {
            color: #1f2937;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }
    </style>
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-schedule-toolbar.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-schedule-results.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-completed.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-history.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-redo-dialog.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-split-modal.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-fifo-modal.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-picklist-modal.css') }}">
@endsection

@section('content')
@include('operator.delivery.partials.schedule-header')

<div class="container-fluid">
    @if(isset($completedOrders) && $completedOrders->count() > 0)
    <div class="section-card delivery-completed">
        <div class="section-header">
            <i class="bi bi-clock-history" aria-hidden="true"></i>
            <h5 id="delivery-completed-title">Pesanan selesai</h5>
            <span class="delivery-completed-count">{{ $completedOrders->count() }} ditampilkan</span>
        </div>
        <p class="delivery-completed-help" id="delivery-completed-help">Maksimal 20 pesanan terbaru dalam jendela Redo 5 hari saat halaman dimuat. Redo tersedia sesuai hak akses hingga tenggat di bawah.</p>
        <div class="table-responsive delivery-completed-scroll" tabindex="0" role="region" aria-labelledby="delivery-completed-title" aria-describedby="delivery-completed-help">
            <table class="table modern-table" id="delivery-completed-results">
                <caption class="visually-hidden">Pesanan selesai, diurutkan dari waktu selesai terbaru. Geser untuk melihat tenggat dan aksi Redo.</caption>
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Customer</th>
                        <th scope="col">Selesai pada</th>
                        <th scope="col">Tenggat Redo</th>
                        <th scope="col">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($completedOrders as $completion)
                        @php
                            $completedAt = is_object($completion->completed_at) ? $completion->completed_at : \Carbon\Carbon::parse($completion->completed_at);
                            $redoUntil = is_object($completion->redo_until) ? $completion->redo_until : \Carbon\Carbon::parse($completion->redo_until);
                        @endphp
                        <tr>
                            <th scope="row"><strong>#{{ $completion->order->id }}</strong></th>
                            <td>{{ $completion->order->customer_name }}</td>
                            <td><time datetime="{{ $completedAt->format('c') }}">{{ $completedAt->format('d M Y') }}<span class="delivery-completed-time">{{ $completedAt->format('H:i') }}</span></time></td>
                            <td class="delivery-completed-deadline"><time datetime="{{ $redoUntil->format('c') }}">{{ $redoUntil->format('d M Y') }}<span class="delivery-completed-time">{{ $redoUntil->format('H:i') }}</span></time></td>
                            <td>
                                @if(Auth::user()->canAccess('delivery_redo'))
                                    <form method="POST" action="{{ route('delivery.pick.redo', $completion->id) }}" class="d-inline js-redo-form" data-redo-options-url="{{ route('delivery.pick.redo-options', $completion->id) }}">
                                        @csrf
                                        <input type="hidden" name="relocation_location" value="">
                                        <button type="button" class="btn-redo js-redo-btn" aria-label="Redo order #{{ $completion->order->id }}" {{ $completion->completion_status !== 'completed' || now()->greaterThan($completion->redo_until) ? 'disabled' : '' }}>
                                            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Redo
                                        </button>
                                    </form>
                                @else
                                    <span class="delivery-completed-no-access">Tanpa akses Redo</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

    <!-- Main Schedule Table (Visible to All) -->
    <div class="section-card">
        <div class="section-header">
            <i class="bi bi-calendar-check"></i>
            <h5>Jadwal Delivery Terdaftar</h5>
        </div>
        @include('operator.delivery.partials.schedule-filters')
        <p class="delivery-results-help" id="delivery-results-help">PCS siap / kebutuhan mengikuti perhitungan FIFO saat halaman dimuat. Geser tabel untuk melihat status dan aksi, tanggal serta nomor order tetap terlihat.</p>
        <div class="table-responsive delivery-results-scroll" tabindex="0" role="region" aria-label="Jadwal delivery aktif" aria-describedby="delivery-results-help">
            <table class="table modern-table" id="delivery-schedule-results" data-empty="{{ $approvedOrders->isEmpty() ? 'true' : 'false' }}">
                <caption class="visually-hidden">Jadwal delivery aktif, diurutkan berdasarkan tanggal pengiriman</caption>
                <thead>
                    <tr>
                        <th scope="col" style="width: 12%">Tanggal / Order</th>
                        <th scope="col" style="width: 18%">Customer</th>
                        <th scope="col">Part &amp; PCS <span class="delivery-column-hint">Siap / kebutuhan</span></th>
                        <th scope="col" style="width: 10%">Status</th>
                        @if((Auth::user()->canAccess('delivery_pick') || Auth::user()->canAccess('delivery_split') || Auth::user()->canAccess('delivery_delete')))
                        <th scope="col" style="width: 18%">Aksi</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @php
                        $scheduleAnnouncements = app(\App\Services\DeliveryAnnouncementDisplay::class)->targets('domestic', $approvedOrders->pluck('id'));
                    @endphp
                    @forelse($approvedOrders as $order)
                    <tr data-schedule-search="{{ $order->id }} {{ $order->customer_name }} {{ $order->items->pluck('part_number')->implode(' ') }}" data-schedule-timing="{{ $order->days_remaining < 0 ? 'overdue' : ($order->days_remaining === 0 ? 'today' : 'upcoming') }}">
                        <th scope="row">
                            <strong>{{ $order->delivery_date->format('d M Y') }}</strong>
                            <span class="delivery-order-number">Order #{{ $order->id }}</span>
                        </th>
                        <td>
                            {{ $order->customer_name }}
                            @if(!empty($order->notes))
                                <div class="mt-1 text-muted" style="font-size: 0.8rem; line-height: 1.35;">
                                    {{ \Illuminate\Support\Str::limit($order->notes, 140) }}
                                </div>
                            @endif
                            <x-delivery-announcement-notes :delivery="$order" surface="local_schedule" :targets="$scheduleAnnouncements->get($order->id, collect())" class="mt-2 mb-0" />
                        </td>
                        <td>
                            @foreach($order->items as $item)
                                <div class="part-item">
                                    <span class="part-name">{{ $item->part_number }}</span>
                                    <span class="part-qty {{ ($item->is_fulfillable ?? false) ? 'ok' : 'warning' }}">
                                        {{ number_format($item->display_fulfilled ?? 0) }} / {{ number_format($item->quantity) }}
                                        <span class="delivery-qty-status">{{ ($item->is_fulfillable ?? false) ? 'Cukup' : 'Belum cukup' }}</span>
                                    </span>
                                    @if(!empty($item->needs_not_full))
                                        <span class="ms-2 badge bg-warning text-dark">Butuh Box Not Full</span>
                                    @endif
                                </div>
                            @endforeach
                        </td>
                        <td>
                            @if($order->days_remaining < 0)
                                <span class="badge badge-overdue">
                                    <i class="bi bi-exclamation-triangle"></i> Overdue
                                </span>
                            @elseif($order->days_remaining === 0)
                                <span class="badge badge-today">
                                    <i class="bi bi-calendar-event"></i> H-0
                                </span>
                            @else
                                <span class="badge badge-pending">
                                    <i class="bi bi-clock"></i> H-{{ $order->days_remaining }}
                                </span>
                            @endif
                            @if(!empty($order->has_pending_additional_approval))
                                <div class="mt-1">
                                    <span class="badge bg-warning text-dark">
                                        <i class="bi bi-hourglass-split"></i> Pending Approval Not Full
                                    </span>
                                </div>
                            @endif
                            @if(!empty($order->is_split_child))
                                <div class="mt-1">
                                    <span class="badge bg-secondary">
                                        <i class="bi bi-diagram-3"></i> Hasil Split
                                    </span>
                                </div>
                            @elseif(!empty($order->has_split_children))
                                <div class="mt-1">
                                    <span class="badge bg-info text-dark">
                                        <i class="bi bi-diagram-3"></i> Delivery Utama Split
                                    </span>
                                </div>
                            @endif
                        </td>
                        @if((Auth::user()->canAccess('delivery_pick') || Auth::user()->canAccess('delivery_split') || Auth::user()->canAccess('delivery_delete')))
                        <td class="delivery-order-actions">
                            <div class="action-buttons">
                                @if(Auth::user()->canAccess('delivery_pick'))
                                @if($order->status === 'completed')
                                    <span class="btn-completed">
                                        <i class="bi bi-check-circle"></i> Selesai
                                    </span>
                                @elseif(!empty($order->has_pending_additional_approval))
                                    <button class="btn-insufficient" disabled title="{{ $order->readiness_reason ?? 'Pending approval box not full' }}">
                                        <i class="bi bi-hourglass-split"></i> Pending Approval
                                    </button>
                                @elseif(!empty($order->has_active_pick_session) && !empty($order->active_pick_owned_by_current_user) && !empty($order->active_pick_resume_url))
                                    <a class="btn-process" href="{{ $order->active_pick_resume_url }}">
                                        <i class="bi bi-arrow-repeat"></i> Lanjutkan Proses
                                    </a>
                                @elseif(!empty($order->has_active_pick_session) && empty($order->active_pick_owned_by_current_user))
                                    <button class="btn-insufficient" disabled title="Sedang diproses oleh {{ $order->active_pick_owner_name ?? 'operator lain' }}">
                                        <i class="bi bi-lock"></i> Sedang Diproses
                                    </button>
                                @elseif(!empty($order->global_pick_lock_active))
                                    <button class="btn-insufficient" disabled title="Order #{{ $order->global_pick_lock_order_id }} sedang diproses oleh {{ $order->active_pick_owner_name ?? 'operator lain' }}">
                                        <i class="bi bi-lock"></i> Terkunci
                                    </button>
                                @elseif($order->has_sufficient_stock)
                                    <button class="btn-process" onclick="openFulfillModal('{{ $order->id }}')">
                                        <i class="bi bi-box-seam"></i> Process
                                    </button>
                                @else
                                    <button class="btn-process" style="background: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db;" onclick="openFulfillModal('{{ $order->id }}')">
                                        <i class="bi bi-info-circle"></i> Detail FIFO
                                    </button>
                                @endif
                                @endif
                                @if(Auth::user()->canAccess('delivery_split'))
                                    @if(!empty($order->can_restore_split))
                                        <form method="POST" action="{{ route('delivery.restore-split', $order->id) }}" class="d-inline js-restore-split-form">
                                            @csrf
                                            <button type="button" class="btn-restore js-restore-split" data-order-id="{{ $order->id }}">
                                                <i class="bi bi-arrow-counterclockwise"></i> Restore
                                            </button>
                                        </form>
                                    @endif
                                    @if(!empty($order->can_split_delivery))
                                        <button type="button"
                                            class="btn-split js-open-split-modal"
                                            data-split-url="{{ route('delivery.split', $order->id) }}"
                                            data-order-id="{{ $order->id }}"
                                            data-customer-name="{{ e($order->customer_name) }}"
                                            data-order-items='@json($order->items->map(fn ($item) => ["part_number" => $item->part_number, "quantity" => (int) $item->quantity])->values())'>
                                            <i class="bi bi-scissors"></i> Split
                                        </button>
                                    @else
                                        <button type="button"
                                            class="btn-insufficient"
                                            disabled
                                            title="{{ $order->split_disabled_reason ?? 'Order ini belum memenuhi syarat split.' }}">
                                            <i class="bi bi-scissors"></i> Split
                                        </button>
                                    @endif
                                @endif
                                @if(Auth::user()->canAccess('delivery_delete') && empty($order->is_split_child) && empty($order->has_split_children))
                                    <button type="button"
                                        class="btn-delete js-delete-delivery"
                                        aria-label="Hapus delivery #{{ $order->id }}"
                                        data-delete-url="{{ route('delivery.destroy', $order->id) }}"
                                        data-order-id="{{ $order->id }}">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                @endif
                            </div>
                        </td>
                        @endif
                    </tr>
                    @empty
                    <tr>
                        <td colspan="{{ ((Auth::user()->canAccess('delivery_pick') || Auth::user()->canAccess('delivery_split') || Auth::user()->canAccess('delivery_delete'))) ? 5 : 4 }}" class="text-center py-5">
                            <div class="empty-state">
                                <i class="bi bi-inbox"></i>
                                <h5>Tidak ada jadwal pengiriman</h5>
                                <p>Pesanan akan muncul di sini setelah disetujui oleh PPC</p>
                            </div>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

@if(isset($historyRows) && $historyRows->count() > 0)
    <div class="section-card delivery-history">
        <div class="section-header">
            <i class="bi bi-archive" aria-hidden="true"></i>
            <h5 id="delivery-history-title">Riwayat pesanan</h5>
            <span class="delivery-history-count">{{ $historyRows->count() }} ditampilkan</span>
        </div>
        <p class="delivery-history-help" id="delivery-history-help">Terbaru lebih dulu. Memuat hingga 50 riwayat Redo/kedaluwarsa dan 50 pesanan dihapus. Waktu menunjukkan penyelesaian atau penghapusan sesuai status.</p>
        <div class="table-responsive delivery-history-scroll" tabindex="0" role="region" aria-labelledby="delivery-history-title" aria-describedby="delivery-history-help">
            <table class="table modern-table" id="delivery-history-results">
                <caption class="visually-hidden">Riwayat pesanan berdasarkan waktu selesai atau dihapus, terbaru lebih dulu</caption>
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Customer</th>
                        <th scope="col">Part &amp; PCS</th>
                        <th scope="col">Selesai / dihapus pada</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($historyRows as $history)
                        @php
                            $order = $history->order;
                            $eventAt = is_object($history->completed_at) ? $history->completed_at : \Carbon\Carbon::parse($history->completed_at);
                        @endphp
                        <tr>
                            <th scope="row">{{ $order ? '#' . $order->id : '-' }}</th>
                            <td>
                                {{ $order?->customer_name ?? '-' }}
                            </td>
                            <td>
                                @if($order)
                                    @foreach($order->items as $item)
                                        <div class="part-item">
                                            <span class="part-name">{{ $item->part_number }}</span>
                                            <span class="delivery-history-quantity">{{ number_format($item->quantity) }} PCS</span>
                                        </div>
                                    @endforeach
                                @else
                                    -
                                @endif
                            </td>
                            <td><time datetime="{{ $eventAt->format('c') }}">{{ $eventAt->format('d M Y') }}<span class="delivery-history-time">{{ $eventAt->format('H:i') }}</span></time></td>
                            <td>
                                @if($history->status_label === 'Deleted')
                                    <span class="badge delivery-history-status is-deleted">
                                        <i class="bi bi-x-circle" aria-hidden="true"></i> Dihapus
                                    </span>
                                @elseif($history->status_label === 'Redone')
                                    <span class="badge delivery-history-status is-redone">
                                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Diulang
                                    </span>
                                @else
                                    <span class="badge delivery-history-status is-expired">
                                        <i class="bi bi-clock" aria-hidden="true"></i> Kadaluarsa
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
</div>

<!-- Picklist Modal -->
<div class="modal fade" id="picklistModal" tabindex="-1" aria-labelledby="picklistModalTitle" aria-describedby="picklistModalDescription">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <span class="delivery-picklist-eyebrow">Sesi picking aktif</span>
                    <h5 class="modal-title" id="picklistModalTitle"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> Dokumen pengambilan</h5>
                    <p class="delivery-picklist-description" id="picklistModalDescription">Siapkan dokumen, lalu lanjutkan verifikasi barang.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup dialog"></button>
            </div>
            <div class="modal-body">
                <div class="delivery-picklist-session" role="status">
                    <i class="bi bi-check-circle" aria-hidden="true"></i>
                    <span id="picklistSessionInfo">Sesi picking aktif</span>
                </div>
                <ol class="delivery-picklist-steps">
                    <li>
                        <span class="delivery-picklist-step-number" aria-hidden="true">1</span>
                        <div>
                            <strong>Buka dokumen pengambilan</strong>
                            <p>Cetak dari browser atau pilih <strong>Save as PDF</strong> pada dialog cetak.</p>
                        </div>
                    </li>
                    <li>
                        <span class="delivery-picklist-step-number" aria-hidden="true">2</span>
                        <div>
                            <strong>Lanjutkan scan</strong>
                            <p>Verifikasi barang setelah dokumen siap.</p>
                        </div>
                    </li>
                </ol>
            </div>
            <div class="modal-footer">
                <a href="#" class="btn delivery-picklist-print" id="btnPrintOrPdf" target="_blank" rel="noopener">
                    <i class="bi bi-printer" aria-hidden="true"></i> Cetak / Simpan PDF
                </a>
                <a href="#" class="btn delivery-picklist-scan" id="btnStartScan">
                    <i class="bi bi-upc-scan" aria-hidden="true"></i> Mulai scan
                </a>
            </div>
        </div>
    </div>
</div>

<!-- Split Modal -->
<div class="modal fade" id="splitDeliveryModal" tabindex="-1" aria-labelledby="splitDeliveryTitle" aria-describedby="splitDeliveryDescription">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <span class="delivery-split-eyebrow">Pengaturan pesanan</span>
                    <h5 class="modal-title" id="splitDeliveryTitle"><i class="bi bi-scissors" aria-hidden="true"></i> Split Delivery</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup dialog"></button>
            </div>
            <form id="splitDeliveryForm" method="POST" action="">
                @csrf
                <div class="modal-body">
                    <p id="splitDeliveryInfo" class="delivery-split-context"></p>
                    <p id="splitDeliveryDescription" class="delivery-split-description">PCS yang dipilih menjadi pesanan baru. Sisa PCS tetap pada pesanan sumber.</p>
                    <div class="delivery-split-list-heading">
                        <h6 id="splitItemsTitle">Part yang akan dipisahkan</h6>
                        <span id="splitSelectionSummary" role="status" aria-live="polite">0 part dipilih</span>
                    </div>
                    <div id="splitItemsContainer" class="table-responsive delivery-split-scroll" tabindex="0" role="region" aria-labelledby="splitItemsTitle" aria-describedby="splitItemsHelp">
                        <!-- rows injected by JS: checkbox, part_number, available qty, qty input -->
                    </div>
                    <p class="delivery-split-help" id="splitItemsHelp">Pilih satu atau lebih part. PCS split harus minimal 1 dan lebih kecil dari PCS sumber.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-warning delivery-split-submit">
                        <i class="bi bi-scissors" aria-hidden="true"></i> Simpan Split
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>






@endsection

<!-- Fulfill Modal -->
<div class="modal fade" id="fulfillModal" tabindex="-1" aria-labelledby="fulfillModalTitle" aria-describedby="fulfillModalDescription">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <span class="delivery-fifo-eyebrow">Rencana pengambilan</span>
                    <h5 class="modal-title" id="fulfillModalTitle"><i class="bi bi-box-seam" aria-hidden="true"></i> Rekomendasi FIFO</h5>
                    <p id="fulfillModalDescription" class="delivery-fifo-description">Periksa kebutuhan part dan urutan box sebelum memulai picking.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup dialog"></button>
            </div>
            <div class="modal-body">
                <div id="fulfillInfo" class="delivery-fifo-context" role="status" aria-live="polite"></div>
                <div class="delivery-fifo-section-heading">
                    <h6>Rincian part</h6>
                    <span>Rekomendasi box ditentukan oleh sistem</span>
                </div>
                <div id="fulfillItems"></div>
            </div>
            <div class="modal-footer">
                <span class="delivery-fifo-footer-note">Rencana ini belum mengubah stok.</span>
                <button type="button" class="btn delivery-fifo-process" id="btnProcessAll">
                    <i class="bi bi-box-seam" aria-hidden="true"></i> Proses Pengambilan
                </button>
            </div>
        </div>
    </div>
</div>

@section('scripts')
<script src="{{ asset('js/pages/delivery-schedule-filters.js') }}?v={{ filemtime(public_path('js/pages/delivery-schedule-filters.js')) }}"></script>
<script>
    const fulfillModal = new bootstrap.Modal(document.getElementById('fulfillModal'));
    const picklistModal = new bootstrap.Modal(document.getElementById('picklistModal'));
    const splitModal = new bootstrap.Modal(document.getElementById('splitDeliveryModal'));
    const splitForm = document.getElementById('splitDeliveryForm');
    const splitDeliveryInfo = document.getElementById('splitDeliveryInfo');
    const splitItemsContainer = document.getElementById('splitItemsContainer');
    const splitSelectionSummary = document.getElementById('splitSelectionSummary');
    const splitSaveButton = splitForm?.querySelector('.delivery-split-submit');
    let currentSplitItems = [];

    function updateSplitSelectionSummary() {
        if (!splitSelectionSummary) return;
        const count = splitItemsContainer.querySelectorAll('.js-split-check:checked').length;
        splitSelectionSummary.textContent = `${count} part dipilih`;
    }

    function renderSplitItems(items) {
        currentSplitItems = Array.isArray(items) ? items : [];
        splitItemsContainer.innerHTML = '';
        if (splitSaveButton) {
            splitSaveButton.disabled = !currentSplitItems.some((item) => parseInt(item.quantity || 0, 10) > 1);
        }

        if (currentSplitItems.length === 0) {
            splitItemsContainer.innerHTML = '<p class="delivery-split-empty">Tidak ada item pada order ini.</p>';
            updateSplitSelectionSummary();
            return;
        }

        const table = document.createElement('table');
        table.className = 'table table-sm delivery-split-table';
        table.innerHTML = `
            <caption class="visually-hidden">Part pesanan sumber dan jumlah PCS yang dapat dipisahkan</caption>
            <thead>
                <tr>
                    <th scope="col"><span class="visually-hidden">Pilih</span></th>
                    <th scope="col">Part Number</th>
                    <th scope="col">PCS sumber</th>
                    <th scope="col">PCS split</th>
                </tr>
            </thead>
            <tbody></tbody>
        `;

        const tbody = table.querySelector('tbody');

        currentSplitItems.forEach((item, idx) => {
            const tr = document.createElement('tr');
            const available = parseInt(item.quantity || 0, 10);
            const max = Math.max(0, available - 1);
            const canSplit = available > 1;

            tr.innerHTML = `
                <td class="delivery-split-select"><input type="checkbox" class="form-check-input js-split-check" data-idx="${idx}" ${canSplit ? '' : 'disabled'}></td>
                <th scope="row" class="delivery-split-part"><span class="js-split-part-number"></span></th>
                <td class="delivery-split-available">${available.toLocaleString('en-US')} PCS</td>
                <td class="delivery-split-quantity">
                    <input type="number" class="form-control form-control-sm js-split-qty" data-idx="${idx}" min="1" max="${max}" value="1" aria-describedby="split-qty-limit-${idx}" disabled>
                    <span class="delivery-split-limit" id="split-qty-limit-${idx}">${canSplit ? `Maks. ${max.toLocaleString('en-US')} PCS` : 'Tidak dapat di-split'}</span>
                </td>
            `;

            tr.querySelector('.js-split-part-number').textContent = item.part_number;
            tr.querySelector('.js-split-check').setAttribute('aria-label', canSplit ? `Pilih part ${item.part_number} untuk split` : `Part ${item.part_number} tidak dapat di-split`);
            tr.querySelector('.js-split-qty').setAttribute('aria-label', `Jumlah split untuk part ${item.part_number}`);

            tbody.appendChild(tr);
        });

        splitItemsContainer.appendChild(table);
        updateSplitSelectionSummary();

        // toggle qty input when checkbox changed
        splitItemsContainer.querySelectorAll('.js-split-check').forEach((ch) => {
            ch.addEventListener('change', (e) => {
                const i = e.target.getAttribute('data-idx');
                const qtyInput = splitItemsContainer.querySelector('.js-split-qty[data-idx="' + i + '"]');
                if (!qtyInput) return;
                qtyInput.disabled = !e.target.checked;
                if (!e.target.checked) qtyInput.value = '1';
                e.target.closest('tr')?.classList.toggle('is-selected', e.target.checked);
                updateSplitSelectionSummary();
            });
        });
    }

    // Use event delegation to reliably handle split button clicks
    document.addEventListener('click', (e) => {
        const button = e.target.closest('.js-open-split-modal');
        if (!button) return;

        const splitUrl = button.getAttribute('data-split-url') || '#';
        const orderId = button.getAttribute('data-order-id') || '-';
        const customerName = button.getAttribute('data-customer-name') || '-';

        try {
            const items = JSON.parse(button.getAttribute('data-order-items') || '[]');
            renderSplitItems(items);
        } catch (error) {
            renderSplitItems([]);
        }

        if (splitForm) {
            splitForm.action = splitUrl;
        }

        if (splitDeliveryInfo) {
            splitDeliveryInfo.textContent = `Order #${orderId} | ${customerName}`;
        }

        splitModal.show();
    });

    document.getElementById('splitDeliveryModal')?.addEventListener('shown.bs.modal', () => {
        splitItemsContainer.querySelector('.js-split-check')?.focus();
    });

    // On submit, gather checked items and inject hidden inputs then submit
    splitForm?.addEventListener('submit', (e) => {
        e.preventDefault();
        // remove previous dynamic inputs
        splitForm.querySelectorAll('.js-dynamic-split-input')?.forEach(n => n.remove());

        const checks = splitItemsContainer.querySelectorAll('.js-split-check');
        const selected = [];

        checks.forEach((ch) => {
            if (!ch.checked) return;
            const idx = ch.getAttribute('data-idx');
            const item = currentSplitItems[parseInt(idx, 10)];
            const qtyInput = splitItemsContainer.querySelector('.js-split-qty[data-idx="' + idx + '"]');
            const qty = qtyInput ? parseInt(qtyInput.value || '0', 10) : 0;
            selected.push({ part_number: item.part_number, quantity: qty, available: parseInt(item.quantity || 0, 10) });
        });

        if (selected.length === 0) {
            WarehouseAlert.error({ title: 'Split Gagal', message: 'Pilih minimal satu part untuk di-split.' });
            return;
        }

        // validate quantities
        for (const s of selected) {
            if (!Number.isInteger(s.quantity) || s.quantity < 1 || s.quantity >= s.available) {
                WarehouseAlert.error({ title: 'Split Gagal', message: `Qty split untuk ${s.part_number} harus antara 1 dan ${s.available - 1}.` });
                return;
            }
        }

        // inject hidden inputs
        selected.forEach((s, i) => {
            const hn1 = document.createElement('input');
            hn1.type = 'hidden';
            hn1.name = `items[${i}][part_number]`;
            hn1.value = s.part_number;
            hn1.className = 'js-dynamic-split-input';
            splitForm.appendChild(hn1);

            const hn2 = document.createElement('input');
            hn2.type = 'hidden';
            hn2.name = `items[${i}][quantity]`;
            hn2.value = String(s.quantity);
            hn2.className = 'js-dynamic-split-input';
            splitForm.appendChild(hn2);
        });

        splitForm.submit();
    });

    document.querySelectorAll('.js-restore-split').forEach((button) => {
        button.addEventListener('click', () => {
            const orderId = button.getAttribute('data-order-id') || '-';
            const form = button.closest('.js-restore-split-form');
            if (!form) {
                return;
            }

            WarehouseAlert.delete({
                title: 'Kembalikan split #' + orderId + '?',
                itemName: 'delivery hasil split ini',
                warningItems: [
                    'Qty pada delivery utama akan ditambahkan kembali',
                    'Delivery hasil split akan diarsipkan'
                ],
                confirmText: 'Ya, Kembalikan',
                onConfirm: () => form.submit()
            });
        });
    });

    function renderFulfillContext(data, blockedReason = null) {
        const info = document.getElementById('fulfillInfo');
        info.innerHTML = `
            <div class="delivery-fifo-context-grid">
                <div><span>Order</span><strong class="js-fifo-order"></strong></div>
                <div><span>Customer</span><strong class="js-fifo-customer"></strong></div>
                <div><span>Tanggal delivery</span><strong class="js-fifo-date"></strong></div>
            </div>
        `;
        info.querySelector('.js-fifo-order').textContent = `#${data.order_id}`;
        info.querySelector('.js-fifo-customer').textContent = data.customer_name;
        info.querySelector('.js-fifo-date').textContent = data.delivery_date;

        if (blockedReason) {
            const warning = document.createElement('div');
            warning.className = 'delivery-fifo-blocked';
            warning.innerHTML = '<i class="bi bi-hourglass-split" aria-hidden="true"></i><span></span>';
            warning.querySelector('span').textContent = blockedReason;
            info.appendChild(warning);
        }
    }

    function openFulfillModal(orderId) {
        currentOrderId = orderId;
        fulfillGateBlockedReason = null;
        pendingProcessItems = [];
        document.getElementById('fulfillItems').innerHTML = '';
        document.getElementById('fulfillInfo').textContent = 'Memuat detail order...';
        fulfillModal.show();

        fetch(`/delivery-stock/${orderId}/fulfill-data`)
            .then(res => res.json())
            .then(data => {
                if (data.is_blocked) {
                    fulfillGateBlockedReason = data.blocked_reason || 'Delivery masih menunggu approval supervisi.';
                    renderFulfillContext(data, fulfillGateBlockedReason);
                    document.getElementById('fulfillItems').innerHTML = '';
                    pendingProcessItems = [];
                    updateProcessButton();
                    return;
                }

                renderFulfillContext(data);
                renderFulfillItems(data.items);
            })
            .catch(() => {
                document.getElementById('fulfillInfo').textContent = 'Gagal memuat data.';
            });
    }

    let pendingProcessItems = [];
    const processBtn = document.getElementById('btnProcessAll');

    function updateProcessButton() {
        const hasError = pendingProcessItems.some(item => item.hasFifoError);
        const isBlocked = !!fulfillGateBlockedReason;
        if (processBtn) {
            processBtn.disabled = hasError || isBlocked;
            processBtn.style.opacity = (hasError || isBlocked) ? '0.6' : '1';
            processBtn.style.pointerEvents = (hasError || isBlocked) ? 'none' : 'auto';
            processBtn.title = isBlocked ? fulfillGateBlockedReason : '';
        }
    }

    function renderFulfillItems(items) {
        const container = document.getElementById('fulfillItems');
        container.innerHTML = '';
        pendingProcessItems = [];

        items.forEach(item => {
            if (item.remaining <= 0) {
                return;
            }

            item.hasFifoError = false;
            item.plannedQty = item.remaining;
            pendingProcessItems.push(item);

            const section = document.createElement('div');
            section.className = 'delivery-fifo-part';
            const partHeadingId = `fifo-part-${item.id}`;
            section.innerHTML = `
                <div class="delivery-fifo-part-header">
                    <div>
                        <span class="delivery-fifo-part-label">Part number</span>
                        <h6 id="${partHeadingId}" class="delivery-fifo-part-number"></h6>
                    </div>
                    <div class="delivery-fifo-part-metrics">
                        <div><span>Sisa permintaan</span><strong>${item.remaining} PCS</strong></div>
                        <div><span>Rencana ambil</span><strong class="js-fifo-planned-qty">${item.plannedQty || item.remaining} PCS</strong></div>
                    </div>
                </div>
                <div class="delivery-fifo-part-body">
                    <div class="fifo-loading" role="status">Menghitung rekomendasi FIFO...</div>
                    <div class="fifo-table" style="display:none;">
                        <div class="delivery-fifo-table-scroll" tabindex="0" role="region" aria-labelledby="${partHeadingId}">
                            <table class="table table-sm align-middle">
                                <caption class="visually-hidden">Urutan box FIFO dan PCS yang akan diambil</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">ID Box</th>
                                        <th scope="col">Palet</th>
                                        <th scope="col">Lokasi</th>
                                        <th scope="col">Tanggal masuk</th>
                                        <th scope="col">Tersedia</th>
                                        <th scope="col">Diambil</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <p class="delivery-fifo-note"><i class="bi bi-info-circle" aria-hidden="true"></i> Rekomendasi FIFO mengikuti sistem dan tidak dapat diubah.</p>
                    </div>
                    <div class="fifo-error alert alert-danger mt-2" style="display:none;"></div>
                </div>
            `;

            section.querySelector('.delivery-fifo-part-number').textContent = item.part_number;

            container.appendChild(section);

            const loadingEl = section.querySelector('.fifo-loading');
            const tableWrap = section.querySelector('.fifo-table');
            const tableBody = section.querySelector('tbody');
            const errorEl = section.querySelector('.fifo-error');

            function loadFifo() {
                const qty = item.remaining;
                loadingEl.style.display = 'block';
                tableWrap.style.display = 'none';
                errorEl.style.display = 'none';

                fetch('{{ route("stock-withdrawal.preview") }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({
                        part_number: item.part_number,
                        pcs_quantity: qty,
                        delivery_order_id: currentOrderId
                    })
                })
                .then(async (res) => {
                    const contentType = res.headers.get('content-type') || '';
                    const isJson = contentType.includes('application/json');
                    const payload = isJson ? await res.json() : null;

                    if (!res.ok) {
                        const message = payload?.message || `Gagal memuat FIFO (HTTP ${res.status})`;
                        throw new Error(message);
                    }

                    if (!payload) {
                        throw new Error('Gagal memuat FIFO (response bukan JSON)');
                    }

                    return payload;
                })
                .then(data => {
                    loadingEl.style.display = 'none';
                    if (data.success) {
                        tableBody.innerHTML = '';
                        if ((!data.locations || data.locations.length === 0) && !data.needs_not_full) {
                            item.hasFifoError = true;
                            errorEl.textContent = 'Tidak ada rekomendasi. Butuh box not full.';
                            errorEl.style.display = 'block';
                            updateProcessButton();
                            return;
                        }

                        item.hasFifoError = !!data.needs_not_full;
                        item.plannedQty = data.planned_qty || qty;
                        section.querySelector('.js-fifo-planned-qty').textContent = `${item.plannedQty} PCS`;
                        
                        if (data.locations && data.locations.length > 0) {
                            data.locations.forEach(loc => {
                                const labels = `${loc.is_not_full ? '<span class="badge bg-warning text-dark ms-1">Not Full</span>' : ''}${loc.is_reserved ? '<span class="badge bg-info text-dark ms-1">Reserved</span>' : ''}`;
                                tableBody.innerHTML += `
                                    <tr>
                                        <td>${escapeRedoHtml(loc.box_number)} ${labels}</td>
                                        <td>${escapeRedoHtml(loc.pallet_number)}</td>
                                        <td>${escapeRedoHtml(loc.warehouse_location)}</td>
                                        <td>${escapeRedoHtml(loc.stored_date)}</td>
                                        <td>${escapeRedoHtml(loc.available_pcs)}</td>
                                        <td class="fw-bold text-primary">${escapeRedoHtml(loc.will_take_pcs)}</td>
                                    </tr>
                                `;
                            });
                            tableWrap.style.display = 'block';
                        } else {
                            tableWrap.style.display = 'none';
                        }
                        
                        if (data.needs_not_full) {
                            errorEl.className = 'fifo-error alert alert-warning mt-2';
                            errorEl.textContent = `Kekurangan: Butuh Box Not Full (${data.not_full_pcs_needed} Pcs). Proses pengambilan dikunci sampai box not-full tersedia.`;
                            errorEl.style.display = 'block';
                        }
                        
                        updateProcessButton();
                    } else {
                        item.hasFifoError = true;
                        errorEl.textContent = data.message || 'Tidak dapat menghitung FIFO.';
                        errorEl.style.display = 'block';
                        updateProcessButton();
                    }
                })
                .catch((error) => {
                    loadingEl.style.display = 'none';
                    item.hasFifoError = true;
                    errorEl.textContent = error?.message || 'Gagal memuat FIFO.';
                    errorEl.style.display = 'block';
                    updateProcessButton();
                });
            }

            loadFifo();
        });
    }

    document.getElementById('btnProcessAll').addEventListener('click', function() {
        if (fulfillGateBlockedReason) {
            showToast(fulfillGateBlockedReason, 'warning');
            return;
        }

        if (pendingProcessItems.length === 0) {
            showToast('Tidak ada item untuk diproses.', 'warning');
            return;
        }

        const button = this;
        button.disabled = true;
        button.style.opacity = '0.6';
        button.style.pointerEvents = 'none';

        fetch(`/delivery-stock/${currentOrderId}/start-pick`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        })
        .then(res => res.json())
        .then(data => {
            if (data.session_id) {
                document.getElementById('picklistSessionInfo').textContent = `Sesi picking #${data.session_id} aktif`;
                const printBtn = document.getElementById('btnPrintOrPdf');
                const printPreviewUrl = data.print_preview_url || data.pdf_url;
                printBtn.href = printPreviewUrl;
                printBtn.onclick = function(e) {
                    e.preventDefault();
                    window.open(printPreviewUrl, '_blank');
                };
                
                document.getElementById('btnStartScan').href = data.scan_url;
                fulfillModal.hide();
                picklistModal.show();
            } else {
                button.disabled = false;
                button.style.opacity = '1';
                button.style.pointerEvents = 'auto';
                showToast(data.message || 'Gagal membuat pick session.', 'danger');
            }
        })
        .catch(() => {
            button.disabled = false;
            button.style.opacity = '1';
            button.style.pointerEvents = 'auto';
            showToast('Gagal proses.', 'danger');
        });
    });

    document.querySelectorAll('.js-delete-delivery').forEach((btn) => {
        btn.addEventListener('click', () => {
            const deleteUrl = btn.getAttribute('data-delete-url') || '#';
            const orderId = btn.getAttribute('data-order-id') || '-';

            WarehouseAlert.delete({
                title: 'Hapus Jadwal #' + orderId + '?',
                itemName: 'jadwal delivery ini',
                warningItems: [
                    'Tindakan ini <strong>tidak dapat dibatalkan</strong>'
                ],
                confirmText: 'Ya, Hapus',
                onConfirm: () => {

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = deleteUrl;
                form.innerHTML = `
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <input type="hidden" name="_method" value="DELETE">
                `;
                document.body.appendChild(form);
                form.submit();
                }
            });
        });
    });
    async function fetchRedoOptions(optionsUrl, query = '') {
        const url = new URL(optionsUrl, window.location.origin);
        if (query) {
            url.searchParams.set('q', query);
        }

        const response = await fetch(url.toString(), {
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const payload = await response.json();
        if (!response.ok || !payload.success) {
            throw new Error(payload.message || 'Gagal mengambil data redo.');
        }

        return payload;
    }

    function mergeLocationOptions(defaultCode, availableLocations = []) {
        const seen = new Set();
        const options = [];

        const normalizedDefault = (defaultCode || '').trim().toUpperCase();
        if (normalizedDefault !== '') {
            options.push({ code: normalizedDefault, label: `${normalizedDefault} (Lokasi Saat Ini)` });
            seen.add(normalizedDefault);
        }

        (availableLocations || []).forEach((loc) => {
            const code = (loc.code || '').trim().toUpperCase();
            if (!code || seen.has(code)) {
                return;
            }

            options.push({ code, label: code });
            seen.add(code);
        });

        return options;
    }

    function escapeRedoHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (char) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        })[char]);
    }

    function renderLocationDropdown(container, options, selectedCode, query = '') {
        if (!container) return;

        const q = (query || '').trim().toUpperCase();
        const filtered = options.filter((opt) => !q || opt.code.includes(q));

        if (filtered.length === 0) {
            container.innerHTML = '<p class="delivery-redo-empty">Tidak ada lokasi yang cocok.</p>';
            return;
        }

        container.innerHTML = filtered.map((opt) => {
            const selected = opt.code === selectedCode;
            return `<button type="button" class="delivery-redo-option js-redo-location-option${selected ? ' is-selected' : ''}" data-code="${escapeRedoHtml(opt.code)}" aria-pressed="${selected}">${escapeRedoHtml(opt.label)}</button>`;
        }).join('');
    }

    async function openRedoDialog(form) {
        const trigger = form.querySelector('.js-redo-btn');
        if (trigger?.getAttribute('aria-busy') === 'true') return;
        const optionsUrl = form.getAttribute('data-redo-options-url');
        if (!optionsUrl) {
            WarehouseAlert.error({
                title: 'Redo Gagal',
                message: 'Endpoint opsi redo tidak ditemukan.'
            });
            return;
        }

        let optionsPayload;
        const triggerMarkup = trigger?.innerHTML;
        if (trigger) {
            trigger.disabled = true;
            trigger.setAttribute('aria-busy', 'true');
            trigger.textContent = 'Memuat lokasi…';
        }
        try {
            optionsPayload = await fetchRedoOptions(optionsUrl);
        } catch (error) {
            WarehouseAlert.error({
                title: 'Redo Gagal',
                message: error.message || 'Gagal memuat data redo.'
            });
            return;
        } finally {
            if (trigger) {
                trigger.disabled = false;
                trigger.removeAttribute('aria-busy');
                trigger.innerHTML = triggerMarkup;
            }
        }

        const targets = Array.isArray(optionsPayload.targets) ? optionsPayload.targets : [];
        if (targets.length > 1) {
            const sourcePallets = escapeRedoHtml(targets.map((target) => target.pallet_number).filter(Boolean).join(', ') || '-');
            const availableCodes = (optionsPayload.available_locations || [])
                .map((location) => String(location.code || '').trim().toUpperCase())
                .filter(Boolean);
            const options = availableCodes.map((code) => `<option value="${escapeRedoHtml(code)}">${escapeRedoHtml(code)}</option>`).join('');
            const result = await Swal.fire({
                title: 'Pilih lokasi tujuan Redo',
                html: `
                    <div class="delivery-redo-intro">
                        <span class="delivery-redo-eyebrow">Konsolidasi pallet</span>
                        <p>Box dari pallet <strong>${sourcePallets}</strong> akan dikembalikan ke <strong>satu pallet baru</strong>.</p>
                    </div>
                    <label for="redo-consolidated-location" class="delivery-redo-label">Lokasi kosong tujuan</label>
                    <select data-search-select id="redo-consolidated-location" class="form-select" aria-describedby="redo-consolidated-help" required>
                        <option value="">Pilih lokasi kosong...</option>${options}
                    </select>
                    <p id="redo-consolidated-help" class="delivery-redo-hint">Pilih satu lokasi untuk seluruh box. Lokasi diperiksa ulang saat Redo dijalankan.</p>
                `,
                showCancelButton: true,
                confirmButtonText: 'Lanjutkan Redo',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#0C7779',
                cancelButtonColor: '#6B7280',
                reverseButtons: true,
                width: '640px',
                customClass: { popup: 'delivery-redo-dialog' },
                focusConfirm: false,
                didOpen: () => {
                    const location = document.getElementById('redo-consolidated-location');
                    if (window.WarehouseDataSelect) window.WarehouseDataSelect.focus(location);
                    else location?.focus();
                },
                preConfirm: () => {
                    const code = (document.getElementById('redo-consolidated-location')?.value || '').trim().toUpperCase();
                    if (!code) {
                        Swal.showValidationMessage('Pilih satu lokasi kosong untuk pallet hasil konsolidasi.');
                        return false;
                    }
                    return code;
                }
            });

            if (!result.isConfirmed) {
                return;
            }

            const hiddenInput = form.querySelector('input[name="relocation_location"]');
            if (hiddenInput) hiddenInput.value = result.value;
            form.submit();
            return;
        }

        /*
         * A single-source redo uses the same consolidated-pallet dialog below.
         * The backend always creates a new pallet, even when only one source
         * pallet is involved.
         */
        if (targets.length === 0) {
            WarehouseAlert.error({
                title: 'Redo Gagal',
                message: 'Tidak ada box yang dapat dikembalikan dari delivery ini.'
            });
            return;
        }

        const conflictRows = targets.filter((target) => !!target.conflict);

        const conflictHtml = conflictRows.length > 0
            ? `
                <div class="delivery-redo-notice is-conflict" role="status">
                    <strong>Lokasi bentrok terdeteksi</strong>
                    <ul>
                        ${conflictRows.map((row) => `<li>${escapeRedoHtml(row.pallet_number)} bentrok di ${escapeRedoHtml(row.conflict.location_code)} dengan pallet ${escapeRedoHtml(row.conflict.occupying_pallet_number)}</li>`).join('')}
                    </ul>
                </div>
            `
            : '<p class="delivery-redo-notice is-clear">Tidak ada bentrok lokasi. Lokasi tujuan boleh dikosongkan.</p>';

        let selectedLocation = '';
        let locationOptions = mergeLocationOptions('', optionsPayload.available_locations || []);
        let searchTimeout = null;
        let searchRequestId = 0;

        await Swal.fire({
            title: 'Pilih lokasi tujuan Redo',
            html: `
                <div class="delivery-redo-body">
                    <div class="delivery-redo-intro">
                        <span class="delivery-redo-eyebrow">Konsolidasi pallet</span>
                        <p>Box dari pallet <strong>${escapeRedoHtml(targets.map((target) => target.pallet_number).filter(Boolean).join(', ') || '-')}</strong> akan dikembalikan ke <strong>satu pallet baru</strong>.</p>
                    </div>
                    ${conflictHtml}
                    <label for="redo-location-search" class="delivery-redo-label">Lokasi kosong tujuan${conflictRows.length > 0 ? ' (wajib)' : ' (opsional)'}</label>
                    <input id="redo-location-search" class="form-control" type="text" placeholder="Cari kode lokasi..." autocomplete="off" aria-describedby="redo-location-help" aria-controls="redo-location-suggestions">
                    <p id="redo-location-help" class="delivery-redo-hint">Cari kode lokasi, lalu pilih opsi yang tersedia. Lokasi diperiksa ulang saat Redo dijalankan.</p>
                    <div id="redo-location-suggestions" class="delivery-redo-suggestions" role="group" aria-label="Lokasi kosong tersedia"></div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Lanjutkan Redo',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#0C7779',
            cancelButtonColor: '#6B7280',
            reverseButtons: true,
            width: '640px',
            customClass: { popup: 'delivery-redo-dialog' },
            focusConfirm: false,
            didOpen: async () => {
                const searchInput = document.getElementById('redo-location-search');
                const suggestions = document.getElementById('redo-location-suggestions');

                renderLocationDropdown(suggestions, locationOptions, selectedLocation, searchInput?.value || '');
                searchInput?.focus();

                suggestions?.addEventListener('click', (event) => {
                    const btn = event.target.closest('.js-redo-location-option');
                    if (!btn) return;
                    const code = (btn.getAttribute('data-code') || '').trim().toUpperCase();
                    selectedLocation = code;
                    if (searchInput) {
                        searchInput.value = code;
                    }
                    renderLocationDropdown(suggestions, locationOptions, selectedLocation, searchInput?.value || '');
                    searchInput?.focus();
                });

                searchInput?.addEventListener('input', () => {
                    searchRequestId += 1;
                    selectedLocation = (searchInput.value || '').trim().toUpperCase();
                    renderLocationDropdown(suggestions, locationOptions, selectedLocation, searchInput.value || '');

                    if (searchTimeout) {
                        clearTimeout(searchTimeout);
                    }

                    searchTimeout = setTimeout(async () => {
                        const requestId = searchRequestId;
                        try {
                            const payload = await fetchRedoOptions(optionsUrl, (searchInput.value || '').trim());
                            if (requestId !== searchRequestId) return;
                            locationOptions = mergeLocationOptions('', payload.available_locations || []);
                            renderLocationDropdown(suggestions, locationOptions, selectedLocation, searchInput.value || '');
                        } catch (error) {
                            if (requestId !== searchRequestId) return;
                            if (suggestions) suggestions.innerHTML = '<p class="delivery-redo-empty" role="status">Gagal memuat lokasi. Coba ketik lagi.</p>';
                        }
                    }, 250);
                });
            },
            willClose: () => {
                searchRequestId += 1;
                if (searchTimeout) clearTimeout(searchTimeout);
            },
            preConfirm: () => {
                const searchInput = document.getElementById('redo-location-search');
                const candidate = (selectedLocation || searchInput?.value || '').trim().toUpperCase();

                if (conflictRows.length > 0 && candidate === '') {
                    Swal.showValidationMessage('Lokasi bentrok. Pilih lokasi tujuan dari dropdown.');
                    return false;
                }

                return {
                    relocationLocation: candidate,
                };
            }
        }).then((result) => {
            if (!result.isConfirmed) {
                return;
            }

            const hiddenInput = form.querySelector('input[name="relocation_location"]');
            if (hiddenInput) {
                hiddenInput.value = (result.value?.relocationLocation || '');
            }

            form.submit();
        });
    }

    document.querySelectorAll('.js-redo-form .js-redo-btn').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            const form = button.closest('.js-redo-form');
            if (!form) {
                return;
            }

            openRedoDialog(form);
        });
    });
</script>
@endsection
