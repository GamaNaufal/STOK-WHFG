<?php

namespace App\Console\Commands;

use Illuminate\Cache\RedisStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class CheckReadCache extends Command
{
    protected $signature = 'read-cache:check {--redis : Uji Redis tampilan sebelum mengaktifkannya}';

    protected $description = 'Periksa koneksi, baca/tulis, TTL Redis, dan lock cache tampilan';

    public function handle(): int
    {
        $active = config('read_cache.store') ?: config('cache.default');
        $name = $this->option('redis') ? 'read_redis' : $active;
        $this->line('Cache tampilan '.(config('read_cache.enabled') ? 'aktif' : 'nonaktif')." ($active). Menguji $name.");
        $key = 'whfg:probe:'.Str::uuid();
        $value = ['check' => $key];
        $step = 'koneksi';
        $start = hrtime(true);

        try {
            $cache = Cache::store($name);
            $store = $cache->getStore();
            $step = 'penguncian';
            $lock = $cache->lock($key.':fill', 15);
            if (! $lock->get()) {
                throw new RuntimeException();
            }

            try {
                if ($cache->lock($key.':fill', 15)->get()) {
                    throw new RuntimeException();
                }
                $step = 'penulisan';
                if (! $cache->put($key, $value, 15)) {
                    throw new RuntimeException();
                }
                $step = 'pembacaan';
                if ($cache->many([$key])[$key] !== $value) {
                    throw new RuntimeException();
                }
                if ($store instanceof RedisStore) {
                    $step = 'TTL';
                    $ttl = $store->connection()->ttl($store->getPrefix().$key);
                    if ($ttl < 1 || $ttl > 15) {
                        throw new RuntimeException();
                    }
                }
                $step = 'penghapusan kunci uji';
                if (! $cache->forget($key) || $cache->has($key)) {
                    throw new RuntimeException();
                }
                $step = 'pelepasan lock';
            } finally {
                if (! $lock->release()) {
                    throw new RuntimeException();
                }
            }
        } catch (Throwable $error) {
            // Never print connection parameters or server replies.
            $this->error("Pemeriksaan $name gagal pada tahap $step (".$error::class.').');

            return self::FAILURE;
        }

        $this->info(sprintf('Pemeriksaan %s berhasil dalam %.1f ms.', $name, (hrtime(true) - $start) / 1e6));

        return self::SUCCESS;
    }
}
