<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('read_cache.store') === 'read_redis') {
            if (getenv('WHFG_TEST_REDIS') !== '1' || config('cache.stores.read_redis.connection.host') !== '127.0.0.1') {
                throw new \LogicException('Redis tests require WHFG_TEST_REDIS=1 and an isolated loopback server.');
            }
            // RefreshDatabase rolls back SQL, but cannot roll back Redis.
            config(['cache.stores.read_redis.prefix' => 'whfg-test:'.\Illuminate\Support\Str::uuid().':']);
        }
    }
}
