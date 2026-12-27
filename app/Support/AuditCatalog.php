<?php

namespace App\Support;

use App\Models\AuditLog;

/** Shared vocabulary for the filter, activity rows, detail and both query paths. */
final class AuditCatalog
{
    public const SCOPES = ['domestic' => 'Lokal', 'export' => 'Ekspor', 'general' => 'Umum'];

    public const PROCESSES = [
        'receipt' => 'Stok masuk', 'movement' => 'Perpindahan stok',
        'planning' => 'Rencana & alokasi', 'picking' => 'Picking & scan',
        'withdrawal' => 'Pengambilan stok', 'correction' => 'Koreksi & kondisi',
        'opname' => 'Stock Opname', 'admin' => 'Master & akses',
    ];

    // Each alternative matches type, optionally action and model. A leading ! excludes the listed values.
    // Keep unknown actions on known types accessible through the process even on older records.
    private const EVENTS = [
        'receipt' => [
            'receive' => ['Terima stok', ['stock_input export_receiving_batch export_stock_receipt']],
            'place' => ['Tempatkan box', ['export_stock_placement']],
        ],
        'movement' => [
            'move_box' => ['Pindah box', ['box_pallet_moved']],
            'move_pallet' => ['Pindah pallet', ['pallet_location_moved export_pallet_location_moved']],
            'merge' => ['Gabung pallet', ['pallet_merged export_pallet_merge']],
            'return_pallet' => ['Kembalikan ke penyimpanan', ['export_pallet_plan', 'boxes_returned']],
        ],
        'planning' => [
            'plan' => ['Rencana delivery', ['export_delivery_plan']],
            'plan_pallet' => ['Perencanaan pallet', ['export_pallet_plan', '!boxes_returned']],
            'fulfillment' => ['Kesiapan dan revisi pemenuhan', ['export_fulfillment', '!completed']],
            'allocate' => ['Alokasi stok', ['delivery_assignment export_stock_reservation export_allocation_notice']],
            'owner' => ['Reservasi dan pemilik stok', ['export_customer_stock']],
            'announce_delivery' => ['Pengumuman delivery', ['delivery_announcement']],
        ],
        'picking' => [
            'start' => ['Mulai picking', ['delivery_pick export_picking', 'started']],
            'verify' => ['Verifikasi box', ['delivery_pick export_picking', 'verified verification_started']],
            'scan' => ['Scan final', ['delivery_pick', 'scanned']],
            'issue' => ['Kendala scan', ['delivery_issue export_picking_issue'], ['export_picking', 'wrong']],
            'stop' => ['Pembatalan dan penghentian', ['delivery_pick export_picking', 'cancelled terminated timed_out verification_cancelled']],
        ],
        'withdrawal' => [
            'out' => ['Stok keluar', ['stock_withdrawal delivery_pick export_fulfillment', 'completed'], ['delivery_pickup', 'completed']],
            'return' => ['Stok dikembalikan', ['stock_withdrawal', 'reversed'], ['delivery_redo']],
        ],
        'correction' => [
            'edit' => ['Koreksi box', ['other', 'box_updated_by_admin_warehouse'], ['export_stock_admin', 'updated', 'ExportStockBox']],
            'limit' => ['Koreksi pallet', ['export_stock_admin', 'updated', 'ExportStockPallet']],
            'delete_box' => ['Hapus box', ['other', 'box_deleted_by_stock_view'], ['export_stock_admin', 'deleted', 'ExportStockBox']],
            'delete_pallet' => ['Hapus pallet', ['other', 'pallet_deleted_by_stock_view'], ['export_stock_admin', 'deleted', 'ExportStockPallet']],
            'not_full' => ['Box Not Full', ['not_full_box export_not_full']],
            'qa' => ['Expired, QA dan packing', ['expired_box export_expired_box']],
            'damage' => ['Penggantian box rusak', ['export_stock_admin', 'damage_replaced']],
        ],
        'opname' => [
            'announce' => ['Umumkan', ['stock_opname export_stock_opname', 'announced']],
            'begin' => ['Mulai', ['stock_opname export_stock_opname', 'started']],
            'pause' => ['Jeda', ['stock_opname export_stock_opname', 'paused']],
            'schedule' => ['Jadwalkan lanjut', ['stock_opname export_stock_opname', 'resume_scheduled']],
            'resume' => ['Lanjutkan', ['stock_opname export_stock_opname', 'resumed']],
            'finish' => ['Selesaikan', ['stock_opname export_stock_opname', 'completed']],
        ],
        'admin' => [
            'master' => ['Data master', ['master_location master_part export_customer']],
            'account' => ['Kelola akun', ['user_management']],
            'profile' => ['Profil pengguna', ['profile']],
            'access' => ['Hak akses dan dashboard', ['role_feature_access']],
        ],
    ];

    private const ALL = [
        'picking' => [['delivery_pick', '!completed'], ['export_picking delivery_issue export_picking_issue']],
        'withdrawal' => [['stock_withdrawal delivery_redo delivery_pickup'], ['delivery_pick export_fulfillment', 'completed']],
        'correction' => [['other export_stock_admin not_full_box export_not_full expired_box export_expired_box']],
        'opname' => [['stock_opname export_stock_opname']],
    ];

    private const GENERAL = ['master_part', 'user_management', 'profile', 'role_feature_access', 'delivery_announcement', 'system'];

    public static function options(): array
    {
        return array_map(fn ($events) => array_map(fn ($event) => $event[0], $events), self::EVENTS);
    }

    private static function rules(string $process, ?string $event = null): array
    {
        if ($event !== null && $event !== '') {
            return isset(self::EVENTS[$process][$event]) ? array_slice(self::EVENTS[$process][$event], 1) : [];
        }

        return self::ALL[$process] ?? array_merge(...array_values(array_map(
            fn ($item) => array_slice($item, 1), self::EVENTS[$process] ?? []
        )));
    }

    public static function process(AuditLog $log): ?string
    {
        // Compile the fixed vocabulary once, including for long streaming exports.
        static $byType = [];
        if (! $byType) {
            foreach (self::PROCESSES as $id => $_) {
                foreach (self::rules($id) as $rule) {
                    foreach (explode(' ', $rule[0]) as $type) {
                        $byType[$type][] = [$id, array_slice($rule, 1)];
                    }
                }
            }
        }
        foreach ($byType[$log->type] ?? [] as [$id, $constraints]) {
            foreach ($constraints as $i => $list) {
                $value = $i === 0 ? $log->action : $log->model;
                if (in_array($value, explode(' ', ltrim($list, '!')), true) === str_starts_with($list, '!')) {
                    continue 2;
                }
            }

            return $id;
        }

        return null;
    }

    public static function scope(AuditLog $log): string
    {
        if (str_starts_with((string) $log->type, 'export_') || str_starts_with((string) $log->model, 'Export')) {
            return 'export';
        }

        return in_array($log->type, self::GENERAL, true) ? 'general' : 'domestic';
    }

    public static function conditions(array $filters, string $prefix): array
    {
        $conditions = $bindings = [];
        if ($scope = $filters['scope'] ?? null) {
            $export = "(SUBSTR({$prefix}type,1,7) = 'export_' OR COALESCE({$prefix}model,'') LIKE 'Export%')";
            $general = $prefix."type IN ('".implode("','", self::GENERAL)."')";
            $conditions[] = match ($scope) {
                'export' => $export,
                'general' => "NOT {$export} AND {$general}",
                'domestic' => "NOT {$export} AND NOT {$general}",
                default => '1 = 0',
            };
        }
        if ($process = $filters['process'] ?? null) {
            $alternatives = [];
            foreach (self::rules($process, $filters['event'] ?? null) as $rule) {
                $clauses = [];
                foreach ($rule as $i => $list) {
                    $column = $prefix.['type', 'action', 'model'][$i];
                    $values = explode(' ', ltrim($list, '!'));
                    $op = str_starts_with($list, '!') ? 'NOT IN' : 'IN';
                    $clauses[] = $column.' '.$op.' ('.implode(',', array_fill(0, count($values), '?')).')';
                    array_push($bindings, ...$values);
                }
                $alternatives[] = '('.implode(' AND ', $clauses).')';
            }
            $conditions[] = $alternatives ? '('.implode(' OR ', $alternatives).')' : '1 = 0';
        }

        return [$conditions, $bindings];
    }
}
