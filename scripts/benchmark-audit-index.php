<?php

declare(strict_types=1);

use App\Exports\ReportSnapshot;
use App\Models\User;
use App\Services\AuditReadIndexer;
use App\Services\AuditTrailActivities;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$rows = filter_var($argv[1] ?? 1000000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 5000000]]);
$samples = filter_var($argv[2] ?? 3, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
$engine = $argv[3] ?? 'sqlite';
if (! $rows || ! $samples || ! in_array($engine, ['sqlite', 'mysql-lab'], true)) {
    exit("Usage: php scripts/benchmark-audit-index.php [rows] [samples] [sqlite|mysql-lab]\n");
}

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, (string) $exception.PHP_EOL);
    exit(1);
});

if ($engine === 'mysql-lab') {
    $port = filter_var(getenv('WHFG_PERF_MYSQL_PORT') ?: 43389, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
    if (! $port) {
        throw new InvalidArgumentException('Invalid dedicated MySQL lab port.');
    }
    $pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', '', [PDO::ATTR_TIMEOUT => 5]);
    $name = 'whfg_audit_perf_'.bin2hex(random_bytes(8));
    $pdo->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    register_shutdown_function(fn () => $pdo->exec("DROP DATABASE `{$name}`"));
    $connection = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port, 'database' => $name,
        'username' => 'root', 'password' => '', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true];
} else {
    $file = tempnam(sys_get_temp_dir(), 'whfg-audit-index-');
    if ($file === false) {
        throw new RuntimeException('Cannot create an isolated SQLite fixture.');
    }
    register_shutdown_function(function () use ($file) {
        DB::purge('audit_index_fixture');
        unlink($file);
    });
    $connection = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true];
}

config(['database.default' => 'audit_index_fixture', 'database.connections.audit_index_fixture' => $connection,
    'cache.default' => 'array', 'session.driver' => 'array', 'logging.default' => 'null']);
Artisan::call('migrate', ['--force' => true]);
$migration = require __DIR__.'/../database/migrations/2026_12_24_000003_create_audit_read_index.php';
$compactMigration = require __DIR__.'/../database/migrations/2026_12_24_000004_compact_audit_search_index.php';
$atomsMigration = require __DIR__.'/../database/migrations/2026_12_24_000005_index_repeated_audit_search_values.php';
$atomsMigration->down();
$compactMigration->down();
$migration->down();
$admin = User::factory()->create(['role' => 'admin']);
if ($engine === 'sqlite') {
    // Only the disposable fixture uses these write settings.
    DB::statement('PRAGMA journal_mode = OFF');
    DB::statement('PRAGMA synchronous = OFF');
    DB::statement('PRAGMA cache_size = -262144');
    DB::statement('PRAGMA temp_store = MEMORY');
    $indexes = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'audit_logs' AND sql LIKE 'CREATE INDEX %'");
    foreach ($indexes as $index) {
        DB::statement('DROP INDEX "'.$index->name.'"');
    }
    DB::statement(<<<'SQL'
        WITH RECURSIVE ids(id) AS (SELECT 1 UNION ALL SELECT id + 1 FROM ids WHERE id < ?),
        source AS (SELECT id, CASE WHEN id % 10 < 2 THEN 'other' ELSE 'stock_input' END AS type,
            CASE WHEN id % 10 < 2 THEN 'box_deleted_by_stock_view' ELSE 'created' END AS action,
            datetime('2025-01-01', printf('+%d hours', (id / 5) % 8760)) AS activity_at,
            CASE WHEN id % 10 < 2 THEN json_object('batch_reference', 'batch-' || (id / 10),
                'boxes', json_array(json_object('box_number', printf('BOX-%09d', id), 'part_number', 'PART-' || (id % 80))))
            ELSE json_object('box_number', printf('BOX-%09d', id), 'part_number', 'PART-' || (id % 80),
                'warehouse_location', 'AREA-' || (id % 40), 'reason', CASE WHEN id % 7919 = 0 THEN 'QA-NEEDLE' ELSE 'warehouse record' END) END AS snapshot FROM ids)
        INSERT INTO audit_logs (id, type, action, model, model_id, user_id, created_at, new_values, old_values, description)
        SELECT id, type, action, CASE WHEN type='other' THEN 'Box' ELSE 'StockInput' END, id, ?, activity_at, snapshot, snapshot, 'Synthetic history' FROM source
        SQL, [$rows, $admin->id]);
    foreach ($indexes as $index) {
        DB::statement($index->sql);
    }
} else {
    for ($offset = 0; $offset < $rows; $offset += 50000) {
        DB::statement(<<<'SQL'
        INSERT INTO audit_logs (id, type, action, model, model_id, user_id, created_at, new_values, old_values, description)
        WITH RECURSIVE digits(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM digits WHERE n < 499),
        ids AS (SELECT ? + 1 + high.n * 100 + low.n AS id FROM digits high JOIN digits low ON low.n < 100),
        source AS (SELECT id, IF(MOD(id,10)<2,'other','stock_input') AS type, IF(MOD(id,10)<2,'box_deleted_by_stock_view','created') AS action,
            DATE_ADD(TIMESTAMP('2025-01-01'), INTERVAL MOD(FLOOR(id/5),8760) HOUR) AS activity_at,
            IF(MOD(id,10)<2, CONCAT('{"batch_reference":"batch-',FLOOR(id/10),'","boxes":[{"box_number":"BOX-',LPAD(id,9,'0'),'","part_number":"PART-',MOD(id,80),'"}]}'),
            CONCAT('{"box_number":"BOX-',LPAD(id,9,'0'),'","part_number":"PART-',MOD(id,80),'","warehouse_location":"AREA-',MOD(id,40),
              '","reason":"',IF(MOD(id,7919)=0,'QA-NEEDLE','warehouse record'),'"}')) AS snapshot FROM ids WHERE id <= ?)
        SELECT id, type, action, IF(type='other','Box','StockInput'), id, ?, activity_at, snapshot, snapshot, 'Synthetic history' FROM source ORDER BY id
        SQL, [$offset, $rows, $admin->id]);
    }
}

$migration->up();
if (getenv('WHFG_PERF_COMPACT_SEARCH') !== '0') {
    $compactMigration->up();
    if (getenv('WHFG_PERF_SEARCH_ATOMS') !== '0') {
        $atomsMigration->up();
    }
}
$indexer = app(AuditReadIndexer::class);
$started = hrtime(true);
$indexer->begin();
while ($remaining = $indexer->buildBatch(5000)) {
    if ($remaining % 100000 === 0) {
        fwrite(STDERR, "Remaining audit ID range: {$remaining}\n");
    }
}
if ($engine === 'sqlite') {
    DB::statement('PRAGMA journal_mode = DELETE');
    DB::statement('PRAGMA synchronous = NORMAL');
}
$state = DB::table('audit_read_state')->first();
echo json_encode(['database' => $engine, 'rows' => $rows, 'build_ms' => round((hrtime(true) - $started) / 1e6, 2),
    'database_bytes' => isset($file) ? filesize($file) : null, 'trigram' => (bool) $state->trigram,
    'compact_search' => (bool) ($state->compact_search ?? false), 'search_atoms' => (bool) ($state->search_atoms ?? false)], JSON_THROW_ON_ERROR).PHP_EOL;

$cases = array_filter(explode(',', getenv('WHFG_PERF_CASES') ?: ''));
$explain = array_filter(explode(',', getenv('WHFG_PERF_EXPLAIN') ?: ''));
$audit = app(AuditTrailActivities::class);
$kernel = app(\Illuminate\Contracts\Http\Kernel::class);
$queries = $sqlMs = 0;
$plans = [];
DB::listen(function ($query) use (&$queries, &$sqlMs, &$plans) {
    $queries++;
    $sqlMs += $query->time;
    if (str_starts_with(strtolower($query->sql), 'select ')
        && (str_contains($query->sql, 'audit_read_activities') || str_contains($query->sql, 'audit_read_trigrams'))) {
        $plans[] = $query;
    }
});
$paths = ['first' => [], 'deep' => ['page' => max(1, (int) floor($rows * .84 / 50))],
    'day' => ['start_date' => '2025-04-12', 'end_date' => '2025-04-12'],
    'json' => ['q' => 'QA-NEEDLE'], 'missing' => ['q' => 'NO-SUCH-REFERENCE'], 'common' => ['q' => 'PART-43'],
    'dense' => ['q' => 'warehouse record'], 'multi' => ['q' => 'PART-4'],
    'numeric' => ['q' => substr(sprintf('%09d', $rows - 1), -7)],
    'http' => [], 'http-common' => ['q' => 'PART-43'], 'http-dense' => ['q' => 'warehouse record']];
$median = static function (array $measurements): ?float {
    if ($measurements === []) {
        return null;
    }
    sort($measurements);
    $middle = intdiv(count($measurements), 2);

    return round(($measurements[$middle] + $measurements[intdiv(count($measurements) - 1, 2)]) / 2, 2);
};
$sourceSignatures = [];
foreach ($paths as $case => $input) {
    if ($cases !== [] && ! in_array($case, $cases, true)) {
        continue;
    }
    $signatureKey = json_encode($input, JSON_THROW_ON_ERROR);
    $comparison = $sourceSignatures[$signatureKey] ?? null;
    foreach ([true, false] as $indexed) {
        if (! $indexed && isset($sourceSignatures[$signatureKey]) && str_starts_with($case, 'http-')) {
            continue;
        }
        config(['app.audit_read_index' => $indexed]);
        $times = $databaseTimes = [];
        $peak = 0;
        for ($i = 0; $i < ($indexed ? $samples : 1); $i++) {
            Paginator::currentPageResolver(fn () => $input['page'] ?? 1);
            $queries = $sqlMs = 0;
            $plans = [];
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $begin = hrtime(true);
            if (str_starts_with($case, 'http')) {
                Auth::setUser($admin);
                $request = Request::create('/audit-trail', 'GET', $input);
                $response = $kernel->handle($request);
                if ($response->getStatusCode() !== 200) {
                    throw new RuntimeException('Unexpected response '.$response->getStatusCode());
                }
                $kernel->terminate($request, $response);
                $page = $response->getOriginalContent()->getData()['auditLogs'];
            } else {
                $page = ReportSnapshot::read(fn () => $audit->paginate($input));
            }
            $times[] = (hrtime(true) - $begin) / 1e6;
            $databaseTimes[] = $sqlMs;
            $peak = max($peak, memory_get_peak_usage() - $memory);
            $signature = [$page->total(), $page->pluck('id')->all(), $page->pluck('activity_member_count')->all(), $page->pluck('activity_box_count')->all()];
            $comparison ??= $signature;
            if ($comparison !== $signature) {
                throw new RuntimeException('Audit history mismatch for '.$case);
            }
            if (! $indexed) {
                $sourceSignatures[$signatureKey] = $signature;
            }
        }
        echo json_encode(['scenario' => $case, 'indexed' => $indexed, 'samples' => count($times), 'first_ms' => round($times[0], 2),
            'median_ms' => $median($times), 'warm_median_ms' => $median(array_slice($times, 1)),
            'sql_median_ms' => $median($databaseTimes), 'queries' => $queries, 'extra_php_peak_bytes' => $peak,
            'total' => $page->total(), 'first_id' => $page->first()?->id, 'last_id' => $page->last()?->id], JSON_THROW_ON_ERROR).PHP_EOL;
        if ($indexed && in_array($case, $explain, true)) {
            foreach ($plans as $statement) {
                $prefix = $engine === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ANALYZE ';
                echo json_encode(['scenario' => $case, 'sql' => $statement->sql,
                    'plan' => DB::select($prefix.$statement->sql, $statement->bindings)], JSON_THROW_ON_ERROR).PHP_EOL;
            }
        }
    }
}
