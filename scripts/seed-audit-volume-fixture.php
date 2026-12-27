<?php

declare(strict_types=1);

use App\Services\AuditReadIndexer;
use App\Services\AuditTrailActivities;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../vendor/autoload.php';

$port = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 40000, 'max_range' => 65535]]);
if (! $port) {
    fwrite(STDERR, "Usage: php scripts/seed-audit-volume-fixture.php <dedicated-loopback-MySQL-port>\n");
    exit(1);
}

$pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', '', [PDO::ATTR_TIMEOUT => 5]);
$database = 'whfg_audit_volume_'.bin2hex(random_bytes(6));
$pdo->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'audit_volume_fixture', 'database.connections.audit_volume_fixture' => [
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port, 'database' => $database,
    'username' => 'root', 'password' => '', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true,
], 'cache.default' => 'array', 'logging.default' => 'null']);

try {
    if (Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }

    $login = 'audit-volume@whfg.test';
    $password = Hash::make('audit-volume-fixture');
    $created = '2026-09-01 06:00:00';
    $actors = [DB::table('users')->insertGetId([
        'name' => 'Audit Volume Fixture', 'email' => $login, 'password' => $password, 'role' => 'admin',
        'is_active' => true, 'created_at' => $created, 'updated_at' => $created,
    ])];
    for ($operator = 1; $operator <= 23; $operator++) {
        $actors[] = DB::table('users')->insertGetId([
            'name' => sprintf('Petugas simulasi %02d', $operator), 'email' => 'operator-'.$operator.'@whfg.test',
            'password' => $password, 'role' => 'warehouse_operator', 'is_active' => true,
            'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    // Counts are activities. A member is one raw audit_logs row.
    $mix = [
        ['activities' => 1093, 'members' => 1, 'type' => 'stock_input', 'action' => 'created', 'model' => 'StockInput', 'label' => 'Input stok'],
        ['activities' => 623, 'members' => 2, 'type' => 'stock_withdrawal', 'action' => 'completed', 'model' => 'DeliveryPickSession', 'label' => 'Pengambilan stok'],
        ['activities' => 18000, 'members' => 1, 'type' => 'other', 'action' => 'box_updated_by_admin_warehouse', 'model' => 'Box', 'label' => 'Perubahan box'],
        ['activities' => 8000, 'members' => 1, 'type' => 'other', 'action' => 'location_updated', 'model' => 'StockLocation', 'label' => 'Perubahan lokasi'],
        ['activities' => 6249, 'members' => 1, 'type' => 'delivery_assignment', 'action' => 'assigned', 'model' => 'DeliveryOrder', 'label' => 'Assignment delivery'],
        ['activities' => 3200, 'members' => 2, 'type' => 'box_pallet_moved', 'action' => 'box_moved_batch', 'model' => 'Box', 'label' => 'Pindah pallet'],
        ['activities' => 2800, 'members' => 2, 'type' => 'other', 'action' => 'box_deleted_by_stock_view', 'model' => 'Box', 'label' => 'Hapus box atau pallet'],
        ['activities' => 2000, 'members' => 2, 'type' => 'export_stock_placement', 'action' => 'placed', 'model' => 'ExportStockBox', 'label' => 'Penempatan ekspor'],
    ];
    $origin = strtotime($created);
    $activity = 0;
    $rows = [];
    foreach ($mix as $template) {
        for ($local = 0; $local < $template['activities']; $local++) {
            $activity++;
            $warehouse = $activity % 5 === 0 ? 'AREA-STAGING' : sprintf('AREA-%02d', 1 + $activity % 28);
            $time = $origin + (($activity * 7919) % (90 * 1440)) * 60;
            for ($member = 0; $member < $template['members']; $member++) {
                $box = sprintf('SIM-%08d', $activity * 2 + $member);
                $snapshot = [
                    'box_number' => $box,
                    'part_number' => sprintf('SIM-PART-%04d', 1 + $activity % 240),
                    'pallet_number' => sprintf('SIM-PLT-%05d', 1 + intdiv($activity, 8)),
                    'warehouse_location' => $warehouse,
                    'activity_reference' => 'SIM-ACT-'.$activity,
                    'batch_reference' => 'SIM-BATCH-'.$activity,
                    'total_box_quantity' => 1 + $activity % 12,
                    'reason' => $activity === 42 ? 'SIMULASI-REFERENSI-UNIK-42' : $template['label'],
                    'boxes' => [['box_number' => $box, 'quantity' => 24 + $activity % 48]],
                ];
                $previous = $snapshot;
                $previous['warehouse_location'] = sprintf('AREA-ASAL-%02d', 1 + $activity % 12);
                $rows[] = [
                    'type' => $template['type'] === 'stock_withdrawal' && $member === 1 ? 'delivery_pick' : $template['type'],
                    'action' => $template['action'], 'model' => $template['model'], 'model_id' => $activity,
                    'user_id' => $actors[$activity % count($actors)], 'description' => $template['label'].' simulasi',
                    'old_values' => $activity % 4 === 0 ? json_encode($previous, JSON_THROW_ON_ERROR) : null,
                    'new_values' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => date('Y-m-d H:i:s', $time + $member),
                ];
                if (count($rows) === 500) {
                    DB::table('audit_logs')->insert($rows);
                    $rows = [];
                }
            }
        }
    }
    if ($rows !== []) {
        DB::table('audit_logs')->insert($rows);
    }

    $source = app(AuditTrailActivities::class);
    $summary = $source->summary([]);
    $expected = ['total_actions' => 41965, 'stock_inputs' => 1093, 'stock_withdrawals' => 623, 'delivery_redos' => 0];
    if ($summary !== $expected) {
        throw new RuntimeException('Fixture summary differs from the reference: '.json_encode($summary, JSON_THROW_ON_ERROR));
    }

    $indexer = app(AuditReadIndexer::class);
    $start = hrtime(true);
    $indexer->begin();
    while ($indexer->buildBatch(5000)) {
    }
    $state = DB::table('audit_read_state')->first();
    $logs = DB::table('audit_logs')->count();
    $grouped = DB::table('audit_read_activities')->where('member_count', '>', 1)->count();
    if ($state->phase !== 'ready' || ! $state->search_atoms || DB::table('audit_read_dirty')->exists()
        || DB::table('audit_read_activities')->count() !== $summary['total_actions']
        || DB::table('audit_read_members')->count() !== $logs) {
        throw new RuntimeException('The fixture read index is incomplete.');
    }

    echo json_encode(['database' => $database, 'port' => $port, 'email' => $login, 'source_logs' => $logs,
        'summary' => $summary, 'grouped_activities' => $grouped, 'mix' => $mix,
        'index_phase' => $state->phase, 'build_ms' => round((hrtime(true) - $start) / 1e6, 2),
        'broad_search' => 'AREA-STAGING', 'broad_search_total' => $source->paginateSource(['q' => 'AREA-STAGING'])->total(),
        'last_page' => (int) ceil($summary['total_actions'] / 50)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $exception) {
    DB::purge('audit_volume_fixture');
    $pdo->exec("DROP DATABASE `{$database}`");
    throw $exception;
}
