<?php

namespace App\Exports;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditCatalog;
use App\Support\AuditLogPresenter;
use Generator;

final class AuditWorkbookSummary
{
    private array $processes = [];
    private array $movements = [];
    private array $opname = [];
    private array $users = [];
    private array $customers = [];
    private array $parts = [];
    private array $checks = [];
    private array $actions = [];

    public function part(mixed $part): void
    {
        if (is_scalar($part) && $part !== '' && $part !== '-') {
            $this->parts[(string) $part] = true;
        }
    }

    public function record(AuditLog $log, array $data, string $process, ?int $boxes, ?int $pcs, ?string $check): void
    {
        $this->processes[$process] = ($this->processes[$process] ?? 0) + 1;
        $action = AuditLogPresenter::headline($log);
        $this->actions[$action] = ($this->actions[$action] ?? 0) + 1;
        if ($log->user_id) {
            $this->users[$log->user_id] = true;
        }
        if (is_string($data['customer_name'] ?? null) && trim($data['customer_name']) !== '') {
            $this->customers[trim($data['customer_name'])] = true;
        }
        if (is_array($data['part_numbers'] ?? null)) {
            foreach ($data['part_numbers'] as $part) {
                $this->part($part);
            }
        } else {
            $this->part($data['part_number'] ?? null);
        }
        $movement = match (true) {
            in_array($log->type, ['stock_input', 'export_stock_receipt', 'export_receiving_batch'], true) => 'Stok masuk',
            $log->action === 'completed' && in_array($log->type, ['stock_withdrawal', 'delivery_pick', 'delivery_pickup', 'export_fulfillment'], true) => 'Stok keluar',
            $log->type === 'delivery_redo' || ($log->type === 'stock_withdrawal' && $log->action === 'reversed') => 'Pengembalian',
            $log->type === 'box_pallet_moved' => 'Pindah box',
            $log->type === 'export_stock_placement' => 'Penempatan',
            default => null,
        };
        if ($movement) {
            $this->movements[$movement] ??= ['activities' => 0, 'boxes' => 0, 'pcs' => 0, 'missingBoxes' => 0, 'missingPcs' => 0];
            $stats = &$this->movements[$movement];
            $stats['activities']++;
            $stats['boxes'] += $boxes ?? 0;
            $stats['pcs'] += $pcs ?? 0;
            $stats['missingBoxes'] += (int) ($boxes === null);
            $stats['missingPcs'] += (int) ($pcs === null);
        }
        if ($movement === 'Stok keluar' && $check) {
            $this->checks[$check] = ($this->checks[$check] ?? 0) + 1;
        }
        if (in_array($log->type, ['stock_opname', 'export_stock_opname'], true) && $log->action === 'completed') {
            foreach (['present' => 'Box saat pemeriksaan', 'found' => 'Box ditemukan', 'missing' => 'Box belum ditemukan',
                'arrivals' => 'Box baru', 'departed' => 'Box keluar', 'ng' => 'Scan NG', 'duplicates' => 'Scan duplikat'] as $key => $label) {
                if (is_numeric($data[$key] ?? null)) {
                    $this->opname[$label] = ($this->opname[$label] ?? 0) + (int) $data[$key];
                }
            }
        }
    }

    public function sheet(array $filters, User $owner, int $activityCount, int $logCount, AuditFifoReport $fifo): array
    {
        return [
            'title' => '01 Ringkasan', 'headings' => ['Audit Trail WHFG', 'Informasi', 'Hasil', 'Cara membaca'],
            'widths' => [25, 44, 34, 69], 'header_height' => 32,
            'rows' => $this->rows($filters, $owner, $activityCount, $logCount, $fifo),
            'highlights' => [0 => ['Hasil filter' => 'positive', 'Stok keluar' => 'positive', 'Filter aktif' => 'neutral']],
        ];
    }

    private function rows(array $filters, User $owner, int $activityCount, int $logCount, AuditFifoReport $fifo): Generator
    {
        $scope = $filters['scope'] ?? '';
        $process = $filters['process'] ?? '';
        $event = $filters['event'] ?? '';
        $actor = $filters['user_id'] ?? '';
        $person = match (true) {
            $actor === 'system' => 'Sistem / petugas tidak tercatat',
            ! filled($actor) => 'Semua petugas',
            default => User::whereKey($actor)->value('name') ?? 'Petugas #'.$actor,
        };
        yield ['Hasil filter', 'Total aktivitas', $activityCount, $activityCount ? 'Satu baris per kegiatan pada Daftar Aktivitas, mencakup semua halaman.' : 'Tidak ada aktivitas sesuai filter.'];
        yield ['Hasil filter', 'Catatan audit', $logCount, 'Satu kegiatan dapat memiliki beberapa catatan asli. Lihat Referensi Audit.'];
        yield ['Filter aktif', 'Periode aktivitas', ($filters['start_date'] ?? null) ?: 'Awal data', 'Sampai '.(($filters['end_date'] ?? null) ?: 'waktu pembuatan laporan')];
        yield ['Filter aktif', 'Lingkup', AuditCatalog::SCOPES[$scope] ?? 'Semua lingkup'];
        yield ['Filter aktif', 'Proses', AuditCatalog::PROCESSES[$process] ?? 'Semua proses'];
        yield ['Filter aktif', 'Aksi', AuditCatalog::options()[$process][$event] ?? 'Semua aksi'];
        yield ['Filter aktif', 'Petugas', $person];
        yield ['Filter aktif', 'Kata pencarian', filled($filters['q'] ?? '') ? $filters['q'] : 'Tanpa kata pencarian',
            'Pencarian memilih kegiatan lengkap. ID Box yang cocok ditandai di rincian.'];
        foreach (['type' => 'Jenis', 'action' => 'Aksi lama', 'quick_filter' => 'Filter cepat'] as $key => $label) {
            if (filled($filters[$key] ?? null)) {
                $value = $filters[$key];
                yield ['Filter aktif', $label, match ($key) {
                    'type' => AuditLogPresenter::typeLabel($value), 'action' => AuditLogPresenter::actionLabel($value),
                    default => ['box_edit' => 'Koreksi box', 'stock_delete' => 'Penghapusan stok'][$value] ?? $value,
                }];
            }
        }
        yield ['Laporan', 'Diminta oleh', $owner->name, 'Dibuat pada '.now()->format('d/m/Y H:i:s').' ('.config('app.timezone').').'];
        foreach (['Petugas tercatat' => $this->users, 'Part berbeda' => $this->parts, 'Nama customer berbeda' => $this->customers] as $label => $values) {
            if ($values) {
                yield ['Cakupan', $label, count($values), 'Dihitung dari informasi yang tersedia pada kegiatan terpilih.'];
            }
        }
        foreach ($this->movements as $movement => $stats) {
            yield [$movement, 'Jumlah kegiatan', $stats['activities']];
            foreach (['boxes' => ['Jumlah box', 'missingBoxes'], 'pcs' => ['Jumlah PCS', 'missingPcs']] as $field => [$label, $missing]) {
                $n = $stats[$missing];
                yield [$movement, $label, $n === $stats['activities'] ? 'Tidak tercatat' : $stats[$field],
                    $n ? "Jumlah yang diketahui. Ada {$n} kegiatan tanpa data ini." : 'Dihitung sekali per aktivitas. Pengembalian dihitung terpisah.'];
            }
        }
        foreach ($this->opname as $label => $value) {
            yield ['Stock Opname', $label, $value, 'Akumulasi hasil sesi selesai yang tercatat. Scan duplikat tidak menambah jumlah box.'];
        }
        foreach ($this->checks as $label => $count) {
            yield ['Bukti pengeluaran', $label, $count, 'Jumlah kegiatan. Bukti yang tidak lengkap tidak menunjukkan pelanggaran FIFO.'];
        }
        yield from $fifo->summary();
        foreach ($this->processes as $label => $count) {
            yield ['Aktivitas per proses', $label, $count];
        }
        foreach ($this->actions as $label => $count) {
            yield ['Aktivitas per aksi', $label, $count];
        }
    }
}
