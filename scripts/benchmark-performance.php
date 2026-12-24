<?php

declare(strict_types=1);

use App\Http\Controllers\AuditController;
use App\Http\Controllers\ShipmentReportController;
use App\Exports\StreamingWorkbook;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditTrailActivities;
use App\Services\ShipmentReportService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$rows = filter_var($argv[1] ?? 100000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 5000000]]);
$repeats = filter_var($argv[2] ?? 5, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
$export = $argv[3] ?? '';
$engine = $argv[4] ?? 'sqlite';
if (! $rows || ! $repeats || ! in_array($export, ['', 'audit', 'shipment', 'index', 'workbook', 'concurrent', 'http'], true)
    || ! in_array($engine, ['sqlite', 'sqlite-file', 'mysql-lab'], true)) {
    exit("Usage: php scripts/benchmark-performance.php [rows] [repeats] [''|audit|shipment|index|workbook|concurrent|http] [sqlite|sqlite-file|mysql-lab]\n");
}

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if ($export === 'workbook') {
    $file = tempnam(sys_get_temp_dir(), 'whfg-perf-xlsx-');
    try {
        $data = function () use ($rows) {
            for ($index = 1; $index <= $rows; $index++) {
                yield [sprintf('%08d', $index), 12, 'PART-'.($index % 80)];
            }
        };
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $start = hrtime(true);
        (new StreamingWorkbook)->write($file, [['title' => 'Synthetic', 'headings' => ['ID Box', 'PCS', 'Part'], 'rows' => $data()]]);
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        $peak = memory_get_peak_usage() - $memory;
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Cannot reopen the synthetic workbook.');
        }
        $sheets = 0;
        $readRows = 0;
        while (($stream = $zip->getStream('xl/worksheets/sheet'.($sheets + 1).'.xml')) !== false) {
            $sheets++;
            $tail = '';
            while (! feof($stream)) {
                $chunk = $tail.fread($stream, 1048576);
                $bodySize = max(0, strlen($chunk) - 4);
                $tail = substr($chunk, $bodySize);
                // Keep the four bytes required to detect a literal crossing the read boundary.
                $readRows += preg_match_all('/<row /', $chunk, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [, $offset]) {
                    if ($offset >= $bodySize) {
                        $readRows--;
                    }
                }
            }
            fclose($stream);
        }
        $zip->close();
        if ($readRows !== $rows + $sheets) {
            throw new RuntimeException("Unexpected worksheet row count: {$readRows}");
        }
        echo json_encode(['scenario' => 'workbook-scale', 'data_rows' => $rows, 'worksheets' => $sheets,
            'rows_verified_with_headers' => $readRows, 'elapsed_ms' => $ms, 'extra_php_peak_bytes' => $peak,
            'xlsx_bytes' => filesize($file)], JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        unlink($file);
    }
    exit;
}

$database = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
$version = SQLite3::version()['versionString'];
$shared = getenv('WHFG_PERF_SHARED_SCHEMA');
if ($engine === 'sqlite-file') {
    $file = tempnam(sys_get_temp_dir(), 'whfg-perf-sqlite-');
    if ($file === false) {
        throw new RuntimeException('Cannot create the isolated SQLite fixture.');
    }
    $database['database'] = $file;
    register_shutdown_function(function () use ($file) {
        DB::purge('performance_fixture');
        unlink($file);
    });
}
if ($engine === 'mysql-lab') {
    // A dedicated local lab instance, with its own empty datadir. Never read .env credentials.
    $port = filter_var(getenv('WHFG_PERF_MYSQL_PORT') ?: 43389, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
    if (! $port) {
        throw new InvalidArgumentException('Invalid MySQL lab port.');
    }
    $lab = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', '', [PDO::ATTR_TIMEOUT => 5]);
    if ($shared !== false) {
        if ($export !== 'shipment' || ! preg_match('/^whfg_perf_[a-f0-9]{16}$/D', $shared)) {
            throw new RuntimeException('Shared schema must be the benchmark parent fixture.');
        }
        $schema = $shared;
    } else {
        $schema = 'whfg_perf_'.bin2hex(random_bytes(8));
        $lab->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        register_shutdown_function(fn () => $lab->exec("DROP DATABASE `{$schema}`"));
    }
    $version = $lab->query('SELECT VERSION()')->fetchColumn();
    $database = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port, 'database' => $schema,
        'username' => 'root', 'password' => '', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true];
}
config([
    'database.default' => 'performance_fixture',
    'database.connections.performance_fixture' => $database,
    'cache.default' => 'array', 'session.driver' => 'array',
    'logging.default' => 'null',
]);
if ($shared === false) {
    Artisan::call('migrate', ['--force' => true]);
}
$operator = $shared === false ? User::factory()->create(['role' => 'admin']) : User::firstOrFail();
Auth::setUser($operator);
if ($shared === false && $engine === 'mysql-lab' && $rows > 100000 && $rows <= 1000000) {
    // Generate the same fixture server-side at large scale, without sending every JSON field over PDO.
    $sequence = <<<'SQL'
        WITH RECURSIVE digits AS (
            SELECT 0 AS n UNION ALL SELECT n + 1 FROM digits WHERE n < 999
        ), numbers AS (
            SELECT 1 + high.n * 1000 + low.n AS id FROM digits AS high CROSS JOIN digits AS low
        ), records AS (
            SELECT id, FLOOR((id - 1) / 5) AS event_no, CONCAT('PART-', MOD(id, 80)) AS part FROM numbers WHERE id <= ?
        ), dated AS (
            SELECT *, DATE_ADD(TIMESTAMP('2026-07-01 00:00:00'), INTERVAL MOD(event_no, 8760) HOUR) AS occurred_at,
                CONCAT('A-', MOD(event_no, 40)) AS location, JSON_OBJECT('part_number', part, 'pcs_quantity', 12) AS item
            FROM records
        )
        SQL;
    DB::statement("INSERT INTO audit_logs (id, type, action, model, model_id, user_id, description, created_at, old_values, new_values)
        {$sequence}, payloads AS (
            SELECT *, JSON_MERGE_PATCH(
                JSON_OBJECT('part_number', part, 'box_number', LPAD(id, 8, '0'), 'pcs_quantity', 12, 'warehouse_location', location,
                    'boxes', JSON_ARRAY(item, item, item, item, item)),
                CASE WHEN MOD(id, 10) < 2 THEN JSON_OBJECT('batch_reference', CONCAT('delete-', FLOOR(id / 10))) ELSE JSON_OBJECT() END
            ) AS payload
            FROM dated
        )
        SELECT id, IF(MOD(id, 10) < 2, 'other', 'stock_input'), IF(MOD(id, 10) < 2, 'box_deleted_by_stock_view', 'created'),
            IF(MOD(id, 10) < 2, 'Box', 'StockInput'), id, ?, 'Synthetic warehouse record', occurred_at, payload, payload
        FROM payloads", [$rows, $operator->id]);
    DB::statement("INSERT INTO stock_withdrawals (id, user_id, part_number, pcs_quantity, box_quantity, withdrawal_batch_id,
            warehouse_location, status, withdrawn_at, notes)
        {$sequence}
        SELECT id, ?, part, 12, 1, CONCAT('10000000-0000-4000-8000-', LPAD(event_no, 12, '0')), location,
            IF(MOD(event_no, 17) = 0, 'reversed', 'completed'), occurred_at, 'Synthetic warehouse record'
        FROM dated", [$rows, $operator->id]);
} elseif ($engine === 'sqlite-file') {
    $sequence = <<<'SQL'
        WITH RECURSIVE numbers(id) AS (
            SELECT 1 UNION ALL SELECT id + 1 FROM numbers WHERE id < ?
        ), records AS (
            SELECT id, CAST((id - 1) / 5 AS INTEGER) AS event_no, 'PART-' || (id % 80) AS part FROM numbers
        ), dated AS (
            SELECT *, datetime('2026-07-01', printf('+%d hours', event_no % 8760)) AS occurred_at,
                'A-' || (event_no % 40) AS location, json_object('part_number', part, 'pcs_quantity', 12) AS item
            FROM records
        )
        SQL;
    DB::statement("{$sequence}, payloads AS (
            SELECT *, json_patch(
                json_object('part_number', part, 'box_number', printf('%08d', id), 'pcs_quantity', 12, 'warehouse_location', location,
                    'boxes', json_array(json(item), json(item), json(item), json(item), json(item))),
                CASE WHEN id % 10 < 2 THEN json_object('batch_reference', 'delete-' || CAST(id / 10 AS INTEGER)) ELSE json_object() END
            ) AS payload
            FROM dated
        )
        INSERT INTO audit_logs (id, type, action, model, model_id, user_id, description, created_at, old_values, new_values)
        SELECT id, IIF(id % 10 < 2, 'other', 'stock_input'), IIF(id % 10 < 2, 'box_deleted_by_stock_view', 'created'),
            IIF(id % 10 < 2, 'Box', 'StockInput'), id, ?, 'Synthetic warehouse record', occurred_at, payload, payload
        FROM payloads", [$rows, $operator->id]);
    DB::statement("{$sequence}
        INSERT INTO stock_withdrawals (id, user_id, part_number, pcs_quantity, box_quantity, withdrawal_batch_id,
            warehouse_location, status, withdrawn_at, notes)
        SELECT id, ?, part, 12, 1, printf('10000000-0000-4000-8000-%012d', event_no), location,
            IIF(event_no % 17 = 0, 'reversed', 'completed'), occurred_at, 'Synthetic warehouse record'
        FROM dated", [$rows, $operator->id]);
} elseif ($shared === false) DB::transaction(function () use ($operator, $rows) {
    for ($start = 1; $start <= $rows; $start += 500) {
        $logs = $lines = [];
        for ($id = $start; $id < min($start + 500, $rows + 1); $id++) {
            $event = intdiv($id - 1, 5);
            $date = gmdate('Y-m-d H:i:s', strtotime('2026-07-01 UTC') + 3600 * ($event % 8760));
            $part = 'PART-'.($id % 80);
            $grouped = $id % 10 < 2;
            $values = ['part_number' => $part, 'box_number' => sprintf('%08d', $id), 'pcs_quantity' => 12,
                'warehouse_location' => 'A-'.($event % 40), 'boxes' => array_fill(0, 5, ['part_number' => $part, 'pcs_quantity' => 12])];
            if ($grouped) {
                $values['batch_reference'] = 'delete-'.intdiv($id, 10);
            }
            $logs[] = ['id' => $id, 'type' => $grouped ? 'other' : 'stock_input',
                'action' => $grouped ? 'box_deleted_by_stock_view' : 'created', 'model' => $grouped ? 'Box' : 'StockInput',
                'model_id' => $id, 'user_id' => $operator->id, 'description' => 'Synthetic warehouse record',
                'created_at' => $date, 'old_values' => json_encode($values), 'new_values' => json_encode($values)];
            $lines[] = ['id' => $id, 'user_id' => $operator->id, 'part_number' => $part,
                'pcs_quantity' => 12, 'box_quantity' => 1, 'withdrawal_batch_id' => sprintf('10000000-0000-4000-8000-%012d', $event),
                'warehouse_location' => 'A-'.($event % 40), 'status' => $event % 17 === 0 ? 'reversed' : 'completed',
                'withdrawn_at' => $date, 'notes' => 'Synthetic warehouse record'];
        }
        DB::table('audit_logs')->insert($logs);
        DB::table('stock_withdrawals')->insert($lines);
    }
});

$queries = 0;
$sqlMs = 0.0;
$statements = [];
$explaining = false;
$plans = array_filter(explode(',', getenv('WHFG_PERF_EXPLAIN') ?: ''));
DB::listen(function ($entry) use (&$queries, &$sqlMs, &$statements, &$explaining) {
    if (! $explaining) {
        $queries++;
        $sqlMs += $entry->time;
        $statements[] = $entry;
    }
});
$cases = array_filter(explode(',', getenv('WHFG_PERF_CASES') ?: ''));
$measure = function (string $name, Closure $run, int $samples, ?Closure $describe = null) use (&$queries, &$sqlMs, &$statements, &$explaining, $cases, $plans, $engine) {
    if ($cases !== [] && ! in_array($name, $cases, true)) {
        return;
    }
    $times = $sqlTimes = $appTimes = $counts = $duplicates = $peaks = [];
    for ($i = 0; $i < $samples; $i++) {
        $queries = 0;
        $sqlMs = 0;
        $statements = [];
        gc_collect_cycles();
        memory_reset_peak_usage();
        $initialMemory = memory_get_usage();
        $start = hrtime(true);
        $result = $run();
        $times[] = (hrtime(true) - $start) / 1e6;
        $sqlTimes[] = $sqlMs;
        $appTimes[] = max(0, end($times) - $sqlMs);
        $counts[] = $queries;
        $duplicates[] = $queries - count(array_unique(array_map(fn ($entry) => serialize([$entry->sql, $entry->bindings]), $statements)));
        $peaks[] = memory_get_peak_usage() - $initialMemory;
    }
    $first = $times[0];
    $warm = array_slice($times, 1);
    sort($warm);
    sort($times);
    sort($sqlTimes);
    sort($appTimes);
    $percentile = fn (array $values, float $p) => round($values[(int) ceil(count($values) * $p) - 1], 2);
    echo json_encode(['scenario' => $name, 'samples' => $samples, 'median_ms' => $percentile($times, .5),
        'first_ms' => round($first, 2), 'warm_median_ms' => $warm === [] ? null : $percentile($warm, .5),
        'p95_ms' => $samples >= 20 ? $percentile($times, .95) : null, 'sql_median_ms' => $percentile($sqlTimes, .5),
        'outside_sql_median_ms' => $percentile($appTimes, .5), 'queries' => max($counts), 'duplicate_queries' => max($duplicates),
        'extra_php_peak_bytes' => max($peaks), 'result' => $describe ? $describe($result) : $result], JSON_THROW_ON_ERROR).PHP_EOL;
    if (in_array($name, $plans, true)) {
        $explaining = true;
        foreach ($statements as $statement) {
            if (str_starts_with(strtolower($statement->sql), 'select ')) {
                $prefix = $engine === 'mysql-lab' ? 'EXPLAIN ANALYZE ' : 'EXPLAIN QUERY PLAN ';
                echo json_encode(['scenario' => $name, 'sql_ms' => $statement->time, 'sql' => $statement->sql,
                    'plan' => DB::select($prefix.$statement->sql, $statement->bindings)], JSON_THROW_ON_ERROR).PHP_EOL;
            }
        }
        $explaining = false;
    }
};

$audit = app(AuditTrailActivities::class);
$shipments = app(ShipmentReportService::class);
$now = '2026-07-15';
echo json_encode(['database' => $engine, 'database_version' => $version, 'rows_per_source' => $rows, 'php' => PHP_VERSION]).PHP_EOL;
if ($export === 'http') {
    $kernel = app(\Illuminate\Contracts\Http\Kernel::class);
    $renderStart = null;
    view()->composer(['supervisor.audit.index', 'operator.reports.shipments', 'operator.reports.partials.shipments'], function () use (&$renderStart) {
        $renderStart ??= hrtime(true);
    });
    foreach (['audit-http' => ['/audit-trail', false], 'shipment-http' => ['/reports/withdrawal', false],
        'shipment-tab-http' => ['/reports/withdrawal?status=reversed', true]] as $name => [$path, $json]) {
        $measure($name, function () use ($path, $json, $kernel, $operator, &$renderStart) {
            $renderStart = null;
            Auth::setUser($operator);
            $request = Request::create($path, server: ['HTTP_ACCEPT' => $json ? 'application/json' : 'text/html']);
            $response = $kernel->handle($request);
            $renderMs = $renderStart === null ? null : round((hrtime(true) - $renderStart) / 1e6, 2);
            $kernel->terminate($request, $response);
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected HTTP response: '.$response->getStatusCode());
            }

            return [$response->getContent(), $renderMs];
        }, $repeats, function (array $result) use ($json) {
            [$body, $renderMs] = $result;
            $html = $json ? json_decode($body, true, flags: JSON_THROW_ON_ERROR)['html'] : $body;
            $dom = new \DOMDocument;
            $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            $xpath = new \DOMXPath($dom);

            return ['body_bytes' => strlen($body), 'dom_elements' => $dom->getElementsByTagName('*')->length,
                'last_view_to_response_ms' => $renderMs, 'rows' => $xpath->query('//table/tbody/tr')->length];
        });
    }
    exit;
}
if ($export === 'concurrent') {
    if ($engine !== 'mysql-lab') {
        exit("The concurrency probe requires the MySQL lab.\n");
    }
    $filters = $shipments->filters(Request::create('/'));
    $openPage = function () use ($shipments, $filters) {
        $page = $shipments->page($filters);
        $summary = $shipments->summary($filters['scope']);

        return ['matches' => $page->total(), 'shipped_pcs' => $summary->shipped_pcs,
            'operators' => $shipments->operators($filters['scope'])->count()];
    };
    $measure('shipment-page-idle', $openPage, $repeats);
    $command = [PHP_BINARY, '-d', 'memory_limit=256M', __FILE__, (string) $rows, (string) max(3, $repeats), 'shipment', 'mysql-lab'];
    $environment = array_replace(getenv(), ['WHFG_PERF_SHARED_SCHEMA' => $schema]);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, getcwd(), $environment);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start the benchmark export client.');
    }
    fclose($pipes[0]);
    try {
        fgets($pipes[1]); // Wait for the export client to connect to the same fixture.
        $measure('shipment-page-with-export', $openPage, $repeats);
        echo stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
    }
    if ($status !== 0 || $errors !== '') {
        throw new RuntimeException('The concurrent export client did not finish successfully.');
    }
    exit;
}
if ($export === 'index') {
    if ($engine !== 'mysql-lab') {
        exit("The index probe requires the MySQL lab.\n");
    }
    if (DB::select("SHOW INDEX FROM audit_logs WHERE Key_name = 'audit_group_header_lookup'") !== []) {
        DB::statement('ALTER TABLE audit_logs DROP INDEX audit_group_header_lookup');
    }
    DB::table('audit_logs')->whereRaw('MOD(id, 10) = 0')->update(['type' => 'expired_box', 'action' => 'sent_qa']);
    DB::table('audit_logs')->whereRaw('MOD(id, 40) = 0')->update(['action' => 'bulk_start']);
    DB::table('audit_logs')->whereRaw('MOD(id, 20) = 1')->update(['type' => 'export_expired_box', 'action' => 'bulk_start']);
    $probe = DB::table('audit_logs')->select('id')->where('type', 'expired_box')->where('action', 'bulk_start')
        ->where('id', '>', intdiv($rows, 2))
        ->whereRaw("JSON_CONTAINS(new_values, '9000000', '$.handling_ids') = 1")->orderBy('id')->limit(1);
    foreach (['before', 'after'] as $stage) {
        if ($stage === 'after') {
            $measure('add-index', function () {
                DB::statement('ALTER TABLE audit_logs ADD INDEX audit_group_header_lookup (type, action, id)');
                return 'ok';
            }, 1);
        }
        $plan = DB::select('EXPLAIN ANALYZE '.$probe->toSql(), $probe->getBindings());
        echo json_encode(['stage' => $stage, 'query_plan' => (array) $plan[0]], JSON_THROW_ON_ERROR).PHP_EOL;
        $measure('audit-header-probe-'.$stage, fn () => $probe->first()?->id, $repeats);
        $inputs = array_fill(0, 250, ['type' => 'expired_box', 'action' => 'sent_qa', 'created_at' => '2026-12-01 08:00:00',
            'new_values' => '{"id":9000000}']);
        $measure('audit-insert-250-'.$stage, function () use ($inputs) {
            DB::beginTransaction();
            try {
                return DB::table('audit_logs')->insert($inputs);
            } finally {
                DB::rollBack();
            }
        }, $repeats);
    }
    exit;
}
if ($export !== '') {
    $measure($export.'-xlsx', function () use ($export, $audit, $shipments) {
        $request = Request::create('/', 'GET');
        $response = $export === 'audit'
            ? app(AuditController::class)->export($request, $audit)
            : app(ShipmentReportController::class)->export($request, $shipments);
        $size = $response->getFile()->getSize();
        // Windows can prevent independent test PHP processes from reading a temp file.
        clearstatcache();
        unlink($response->getFile()->getPathname());

        return ['xlsx_bytes' => $size];
    }, $repeats);
    exit;
}

foreach (['all' => [], 'day' => ['start_date' => $now, 'end_date' => $now],
    'month' => ['start_date' => '2026-07-01', 'end_date' => '2026-07-30'],
    'keyword' => ['q' => 'PART-43'], 'far' => []] as $label => $input) {
    Paginator::currentPageResolver(fn () => $label === 'far' ? max(2, intdiv($rows, 100)) : 1);
    $measure('audit-list-'.$label, function () use ($audit, $input) {
        $page = $audit->paginate($input);
        return [$page->total(), $page->pluck('id')->first(), $page->pluck('id')->last()];
    }, $repeats);
    $filters = $shipments->filters(Request::create('/', 'GET', $input));
    $measure('shipment-list-'.$label, function () use ($shipments, $filters) {
        $page = method_exists($shipments, 'page') ? $shipments->page($filters) : $shipments->query($filters)->paginate(15);
        return [$page->total(), $page->pluck('event_key')->first(), $page->pluck('event_key')->last()];
    }, $repeats);
}
$measure('audit-summary', fn () => $audit->summary([]), $repeats);
$measure('audit-detail', fn () => $audit->members(AuditLog::findOrFail(20))->count(), $repeats);
$measure('shipment-summary', fn () => $shipments->summary('domestic'), $repeats);
$measure('shipment-operators', fn () => $shipments->operators('domestic')->count(), $repeats);
$measure('shipment-detail', fn () => $shipments->selectedLines($shipments->filters(Request::create('/')),
    'local-b10000000-0000-4000-8000-000000000020')->count(), $repeats);
