<?php

namespace Tests\Feature;

use App\Models\PartSetting;
use App\Services\DisplayCatalog;
use App\Services\ReadCache;
use Illuminate\Cache\RedisStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class DisplayRedisTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_uses_temporary_keys_and_never_clears_the_store(): void
    {
        config(['read_cache.store' => 'database']);
        Cache::store('database')->put('existing', 'keep', 60);
        $this->artisan('read-cache:check')->assertSuccessful();
        $this->assertSame('keep', Cache::store('database')->get('existing'));
        $this->assertDatabaseCount('cache', 1);
        $this->assertDatabaseCount('cache_locks', 0);
    }

    public function test_failed_redis_reads_fall_back_once_per_request_without_retrying_business_work(): void
    {
        config(['read_cache.store' => 'read_redis', 'read_cache.enabled' => true,
            'cache.stores.read_redis.connection.timeout' => 0]);
        Log::spy();
        $cache = app(ReadCache::class);
        $calls = 0;
        $source = function () use (&$calls) {
            return ++$calls;
        };
        $this->assertSame(1, $cache->remember('parts', 'example', $source, lock: true));
        $this->assertSame(2, $cache->remember('parts', 'example', $source));
        Log::shouldHaveReceived('warning')->once();
        $this->artisan('read-cache:check', ['--redis' => true])->assertFailed();
        $this->expectExceptionMessage('source failed');
        $cache->remember('parts', 'example', fn () => throw new \RuntimeException('source failed'));
    }

    public function test_display_redis_uses_its_own_client_prefix_and_bounded_timeouts(): void
    {
        $default = Cache::store();
        $client = config('database.redis.client');
        config(['read_cache.store' => 'read_redis']);
        $store = Cache::store('read_redis')->getStore();
        $this->assertInstanceOf(RedisStore::class, $store);
        $this->assertInstanceOf(\Predis\Client::class, $store->connection()->client());
        $this->assertSame($store->connection(), $store->lockConnection());
        $this->assertNotEmpty($store->getPrefix());
        $this->assertGreaterThan(0, config('cache.stores.read_redis.connection.read_write_timeout'));
        $this->assertSame($default, Cache::store());
        $this->assertSame($client, config('database.redis.client'));
    }

    public function test_live_redis_preserves_commits_rollbacks_and_ttl(): void
    {
        if (getenv('WHFG_TEST_REDIS') !== '1' || config('cache.stores.read_redis.connection.host') !== '127.0.0.1') {
            $this->markTestSkipped('Requires an isolated Redis instance on loopback.');
        }

        $prefix = 'whfg-test:'.Str::uuid().':';
        config(['read_cache.store' => 'read_redis', 'read_cache.enabled' => true,
            'cache.stores.read_redis.prefix' => $prefix, 'read_cache.ttl.parts' => 60]);
        $store = Cache::store('read_redis')->getStore();
        $redis = $store->connection();
        $this->artisan('read-cache:check', ['--redis' => true])->assertSuccessful();
        $part = PartSetting::create(['part_number' => 'TEST-REDIS', 'qty_box' => 20]);
        $catalog = app(DisplayCatalog::class);
        $this->assertSame(20, $catalog->capacities()->get('TEST-REDIS'));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(20, $catalog->capacities()->get('TEST-REDIS'));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        DB::beginTransaction();
        $part->update(['qty_box' => 30]);
        $this->assertSame(30, $catalog->capacities()->get('TEST-REDIS'));
        DB::rollBack();
        $this->assertSame(20, $catalog->capacities()->get('TEST-REDIS'));
        DB::transaction(fn () => $part->refresh()->update(['qty_box' => 40]));
        $this->assertSame(40, $catalog->capacities()->get('TEST-REDIS'));
        $cache = app(ReadCache::class);
        $this->assertSame('fresh', $cache->remember('parts', 'probe', fn () => 'fresh', lock: true));
        $key = $prefix.'whfg:read:v1:parts:probe';
        $this->assertGreaterThan(0, $redis->ttl($key));
        $this->assertLessThanOrEqual(60, $redis->ttl($key));
        $this->assertSame(0, $redis->exists($key.':fill'));
    }
}
