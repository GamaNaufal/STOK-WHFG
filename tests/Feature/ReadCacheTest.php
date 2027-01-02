<?php

namespace Tests\Feature;

use App\Models\{AuditLog, DeliveryOrder, ExportCustomer, ExportMasterLocation, MasterLocation, PartSetting, User};
use App\Services\{DisplayCatalog, ExpiredBoxService, ExportCustomerStockPolicy, OperationalDashboardService,
    ReadCache, ShipmentReportService, StockFreeze, StockOpnameService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReadCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['read_cache.enabled' => true]);
        if (config('read_cache.store') !== 'read_redis') {
            config(['read_cache.store' => 'array']);
        }
    }

    private function waitForExpiry(string $group, int $seconds): void
    {
        // Carbon time travel does not advance the Redis server clock.
        if (config('read_cache.store') === 'read_redis') {
            usleep((config("read_cache.ttl.$group") * 1000 + 100) * 1000);
        } else {
            $this->travel($seconds)->seconds();
        }
        $this->withoutVite();
    }

    private function queries(callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_catalog_uses_committed_versions_and_never_publishes_rollback_data(): void
    {
        config(['read_cache.store' => 'database']);
        $part = PartSetting::create(['part_number' => '0001', 'qty_box' => 10]);
        $catalog = app(DisplayCatalog::class);
        $this->assertSame(['0001'], $catalog->numbers()->all());
        $this->assertSame(1, $this->queries(fn () => $catalog->capacities()));
        $this->assertSame([], $catalog->deliveryParts()[0]['document_numbers']);
        $version = fn () => DB::table('cache')->where('key', 'like', '%:parts:version')->value('value');
        $before = $version();
        DB::beginTransaction();
        $part->update(['qty_box' => 20]);
        $this->assertSame(20, $catalog->capacities()['0001']);
        $this->assertSame($before, $version());
        DB::rollBack();
        $this->assertSame(10, $catalog->capacities()['0001']);
        $this->assertSame($before, $version());
        DB::transaction(function () use ($part) {
            $part->refresh()->update(['qty_box' => 30]);
            $part->documentNumbers()->create(['document_number' => 'DOC01']);
        });
        $this->assertNotSame($before, $version());
        $this->assertSame(30, $catalog->capacities()['0001']);
        $this->assertSame('DOC01', $catalog->deliveryParts()[0]['document_numbers'][0]['document_number']);
        $part->delete();
        $this->assertSame([], $catalog->numbers()->all());
    }

    public function test_form_options_are_scoped_and_customer_lists_cannot_be_extended_for_another_form(): void
    {
        $catalog = app(DisplayCatalog::class);
        $local = MasterLocation::create(['code' => 'L-01']);
        ExportMasterLocation::create(['code' => 'E-01']);
        $this->assertSame(['L-01'], $catalog->locationLabels(false)->pluck('code')->all());
        $this->assertSame(['E-01'], $catalog->locationLabels(true)->pluck('code')->all());
        $local->update(['code' => 'L-02']);
        $this->assertSame(['L-02'], $catalog->locationLabels(false)->pluck('code')->all());
        $customer = ExportCustomer::create(['name' => 'Active', 'code' => 'C-1', 'is_active' => true]);
        $catalog->customers(true)->push(new ExportCustomer);
        $this->assertCount(1, $catalog->customers(true));
        $customer->update(['is_active' => false]);
        $this->assertCount(0, $catalog->customers(true));
    }

    public function test_aggregate_cache_is_separate_by_scope_filter_role_and_date_and_bypassed_for_details_and_excel(): void
    {
        $this->freezeSecond();
        $actor = User::factory()->create(['role' => 'admin']);
        $request = fn ($params) => Request::create('/', 'GET', $params)->setUserResolver(fn () => $actor);
        $service = app(OperationalDashboardService::class);
        $summary = fn ($params = []) => $service->build($request($params), false, false);
        $this->assertSame(22, $this->queries(fn () => $summary()));
        $this->assertSame(0, $this->queries(fn () => $summary()));
        $this->assertSame(12, $this->queries(fn () => $summary(['scope' => 'export'])));
        $this->assertSame(12, $this->queries(fn () => $summary(['scope' => 'domestic'])));
        $this->assertSame(22, $this->queries(fn () => $summary(['part_number' => 'A'])));
        $this->assertSame(22, $this->queries(fn () => $summary(['refresh' => 1])));
        $this->assertGreaterThan(22, $this->queries(fn () => $service->build($request([]))));
        $this->assertGreaterThan(22, $this->queries(fn () => $service->build($request([]), true)));
        $actor->role = 'supervisi';
        $this->assertSame(22, $this->queries(fn () => $summary()));
        $this->assertSame(0, $this->queries(fn () => $summary()));
        if (config('read_cache.store') === 'read_redis') config(['read_cache.ttl.dashboard' => 1]);
        DeliveryOrder::create(['customer_name' => 'A', 'status' => 'pending', 'delivery_date' => today(), 'sales_user_id' => $actor->id]);
        $this->assertSame(22, $this->queries(fn () => $summary()));
        $this->waitForExpiry('dashboard', 16);
        $this->assertSame(22, $this->queries(fn () => $summary()));
    }

    public function test_notices_keep_user_and_clock_live_and_invalidate_on_announcement_and_start(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'warehouse_operator']);
        $url = route('stock-opname-notices');
        $this->actingAs($admin)->getJson($url)->assertJsonCount(0, 'announcements');
        $service = app(StockOpnameService::class);
        $notice = $service->announce('domestic', 1, (string) Str::uuid(), $admin);
        $this->getJson($url)->assertJsonPath('announcements.0.announcedByCurrentUser', true);
        $this->travel(1)->second();
        $this->actingAs($other)->getJson($url)->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('announcements.0.announcedByCurrentUser', false)
            ->assertJsonMissingPath('announcements.0.author')->assertJsonPath('serverTime', now()->getTimestampMs());
        $service->start('domestic', (string) Str::uuid(), $admin, $notice->id);
        $this->getJson($url)->assertJsonCount(0, 'announcements')->assertJsonPath('activeSessions.0.scope', 'domestic');
        $this->assertNotNull(StockFreeze::active('domestic'));
    }

    public function test_scheduler_always_runs_but_dashboard_reuses_a_recent_success(): void
    {
        $expiry = app(ExpiredBoxService::class);
        $this->assertGreaterThan(0, $this->queries(fn () => $expiry->syncForDashboard(true)));
        $this->assertSame(0, $this->queries(fn () => $expiry->syncForDashboard()));
        if (config('read_cache.store') === 'read_redis') config(['read_cache.ttl.expiry' => 1]);
        $this->assertGreaterThan(0, $this->queries(fn () => $expiry->syncForDashboard(true)));
        $this->waitForExpiry('expiry', 61);
        $this->assertGreaterThan(0, $this->queries(fn () => $expiry->syncForDashboard()));
    }

    public function test_database_notices_use_one_idle_query_and_show_both_scopes_in_deadline_order(): void
    {
        config(['read_cache.store' => 'database']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $url = route('stock-opname-notices');
        $this->assertSame(1, $this->queries(fn () => $this->getJson($url)->assertOk()));
        $service = app(StockOpnameService::class);
        $service->announce('domestic', 3, (string) Str::uuid(), $admin);
        $service->announce('export', 1, (string) Str::uuid(), $admin);
        $this->getJson($url)->assertJsonPath('announcements.0.scope', 'export')
            ->assertJsonPath('announcements.1.scope', 'domestic');
    }

    public function test_badge_cache_and_role_dashboard_follow_a_committed_status_change(): void
    {
        $ppc = User::factory()->create(['role' => 'ppc']);
        $order = DeliveryOrder::create(['customer_name' => 'B', 'status' => 'pending',
            'delivery_date' => today(), 'sales_user_id' => $ppc->id]);
        $this->actingAs($ppc)->get(route('dashboard'))->assertViewHas('stats', fn ($stats) => $stats['pending_approval'] === 1);
        $this->get(route('dashboard'))->assertViewHas('stats', fn ($stats) => $stats['pending_approval'] === 1);
        DB::transaction(fn () => $order->update(['status' => 'approved']));
        $this->get(route('dashboard'))->assertViewHas('stats', fn ($stats) =>
            $stats['pending_approval'] === 0 && $stats['approved_orders'] === 1);
        $this->actingAs(User::factory()->create(['role' => 'sales']))->get(route('dashboard'))
            ->assertViewHas('stats', fn ($stats) => ! isset($stats['pending_approval']) && $stats['approved_orders'] === 1);
    }

    public function test_report_cache_refreshes_on_redo_and_schema_check_runs_once(): void
    {
        $policy = app(ExportCustomerStockPolicy::class);
        $this->assertSame(1, $this->queries(function () use ($policy) {
            for ($i = 0; $i < 100; $i++) $this->assertTrue($policy->ready());
        }));
        $report = app(ShipmentReportService::class);
        $load = fn () => [$report->summary('domestic'), $report->operators('domestic')];
        $this->assertSame(2, $this->queries($load));
        $this->assertSame(0, $this->queries($load));
        AuditLog::create(['type' => 'delivery_redo', 'action' => 'reversed', 'model' => 'DeliveryPickSession', 'model_id' => 1]);
        $this->assertSame(2, $this->queries($load));
    }

    public function test_late_fill_is_ignored_failure_is_not_retried_and_disabled_cache_reads_source(): void
    {
        $cache = app(ReadCache::class);
        $cache->remember('parts', 'sample', function () use ($cache) {
            $cache->invalidate('parts');
            return 'stale';
        });
        $this->assertSame('new', $cache->remember('parts', 'sample', fn () => 'new'));
        config(['read_cache.ttl.parts' => 0]);
        $this->assertSame('live', $cache->remember('parts', 'sample', fn () => 'live'));
        $calls = 0;
        try {
            $cache->remember('dashboard', 'fail', function () use (&$calls) {
                $calls++;
                throw new \RuntimeException('source failure');
            }, lock: true);
            $this->fail('Source failure was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('source failure', $e->getMessage());
        }
        $this->assertSame(1, $calls);
        config(['read_cache.store' => 'missing-store']);
        $this->assertSame('live', $cache->remember('dashboard', 'fail', fn () => 'live', lock: true));
    }
}
