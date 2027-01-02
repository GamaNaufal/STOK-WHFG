<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/** Optional cache for read models. Never run a failed business query twice. */
final class ReadCache
{
    private const PREFIX = 'whfg:read:v1:';

    private ?WeakMap $pending = null;

    // This service is scoped to a request/job. Never cache a failure across requests.
    private bool $redisUnavailable = false;

    private function storeFailed(Throwable $error): void
    {
        if (config('read_cache.store') !== 'read_redis') {
            report($error);
            return;
        }

        if (! $this->redisUnavailable) {
            $this->redisUnavailable = true;
            Log::warning('Redis tampilan tidak tersedia. Pembacaan menggunakan sumber langsung.', [
                'exception_type' => $error::class,
            ]);
        }
    }

    private function store(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store(config('read_cache.store'));
    }

    private function enabled(string $group): bool
    {
        // The idle notice state takes one query, as cheap as a database cache hit.
        if ($group === 'notices') {
            $store = config('read_cache.store') ?: config('cache.default');
            if (config("cache.stores.$store.driver") === 'database') return false;
        }

        return config('read_cache.enabled') && config("read_cache.ttl.$group", 0) > 0;
    }

    public function remember(string $group, string $variant, callable $load, bool $lock = false, bool $refresh = false): mixed
    {
        if ($this->redisUnavailable || ! $this->enabled($group) || app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            return $load();
        }

        $prefix = self::PREFIX.$group.':';
        $version = $prefix.'version';
        // Bound free-text dashboard keys even on stores without expiry sweeping.
        $key = $prefix.($group === 'dashboard' ? (crc32($variant) % 256) : $variant);
        $hit = static fn (array $pair) => ! $refresh && isset($pair[$key])
            && $pair[$key]['version'] === $pair[$version] && $pair[$key]['variant'] === $variant;
        $held = null;
        try {
            try {
                $store = $this->store();
                $pair = $store->many([$version, $key]);
                if ($hit($pair)) {
                    return $pair[$key]['data'];
                }
                if ($lock) {
                    $mutex = $store->lock($key.':fill', 30);
                    $mutex->betweenBlockedAttemptsSleepFor(50)->block(2);
                    $held = $mutex;
                    $pair = $store->many([$version, $key]);
                    if ($hit($pair)) {
                        return $pair[$key]['data'];
                    }
                }
            } catch (LockTimeoutException) {
                return $load();
            } catch (Throwable $error) {
                $this->storeFailed($error);
                return $load();
            }

            $data = $load();
            if ($data !== null) {
                try {
                    // An overlapping commit changes the version, so late fills are ignored.
                    $store->put($key, ['version' => $pair[$version], 'variant' => $variant, 'data' => $data], config("read_cache.ttl.$group"));
                } catch (Throwable $error) {
                    $this->storeFailed($error);
                }
            }

            return $data;
        } finally {
            if ($held) {
                try {
                    $held->release();
                } catch (Throwable $error) {
                    $this->storeFailed($error);
                }
            }
        }
    }

    public function invalidate(string ...$groups): void
    {
        // One callback per group and transaction, including batches of hundreds of boxes.
        // Weak keys disappear on rollback and cannot suppress a later transaction.
        $transaction = app('db.transactions')->callbackApplicableTransactions()->last();
        $this->pending ??= new WeakMap;
        foreach ($groups as $group) {
            if (! $this->enabled($group)) continue;
            if ($transaction) {
                $pending = $this->pending[$transaction] ?? [];
                if (isset($pending[$group])) continue;
                $this->pending[$transaction] = $pending + [$group => true];
            }
            DB::afterCommit(function () use ($group) {
                // Still attempt invalidation after a failed read in this request.
                try {
                    $this->store()->forever(self::PREFIX.$group.':version', (string) Str::uuid());
                } catch (Throwable $error) {
                    $this->storeFailed($error);
                }
            });
        }
    }
}
