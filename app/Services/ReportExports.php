<?php

namespace App\Services;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ReportExports
{
    public const QUEUE = 'report-exports';
    public const TIMEOUT = 900;
    public const WORKER_KEY = 'reports.export.worker';
    private const ACTIVE = ['queued', 'running'];

    public function available(): bool
    {
        return config('queue.report_exports_enabled') && Cache::store('database')->has(self::WORKER_KEY);
    }

    public function pulse(int $seconds = 30): void
    {
        Cache::store('database')->put(self::WORKER_KEY, true, $seconds);
    }

    public function start(User $user, string $kind, array $filters, ?ReportExport $retry = null): ReportExport
    {
        abort_unless($this->available(), 503, 'Antrean Excel belum tersedia. Gunakan unduhan langsung atau coba lagi.');

        return DB::transaction(function () use ($user, $kind, $filters, $retry) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail(['id']);
            $active = ReportExport::where('user_id', $user->id)->whereIn('status', self::ACTIVE)
                ->where('expires_at', '>', now())->first();
            if ($active) {
                $activeFilters = $active->filters;
                ksort($activeFilters);
                ksort($filters);
                abort_unless($active->kind === $kind && $activeFilters === $filters, 429,
                    'Selesaikan ekspor yang sedang disiapkan sebelum memulai laporan lain.');

                return $active;
            }
            if ($retry) {
                $report = ReportExport::whereKey($retry->id)->lockForUpdate()->firstOrFail();
                abort_unless($report->status === 'failed', 409);
                $report->fill(['attempt' => $report->attempt + 1, 'status' => 'queued', 'expires_at' => now()->addHour()])->save();
            } else {
                $report = ReportExport::create(['user_id' => $user->id, 'kind' => $kind, 'filters' => $filters,
                    'status' => 'queued', 'expires_at' => now()->addHour()]);
            }
            Bus::dispatch((new GenerateReportExport($report->id, $report->attempt))->onConnection(self::QUEUE)->onQueue(self::QUEUE));

            return $report;
        });
    }

    public function directory(): string
    {
        return storage_path('app/private/report-queue');
    }

    public function path(ReportExport $report): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.$report->id.'-'.$report->attempt.'.xlsx';
    }

    public function prune(): void
    {
        ReportExport::whereIn('status', self::ACTIVE)->where('expires_at', '<=', now())
            ->update(['status' => 'failed', 'expires_at' => now()->addDay()]);
        ReportExport::where('expires_at', '<=', now())->chunkById(100, function ($reports) {
            foreach ($reports as $report) {
                File::delete($this->path($report));
                $report->delete();
            }
        });
        $orphanedBefore = now()->subDays(2)->timestamp;
        foreach ([$this->directory(), storage_path('app/private/report-downloads')] as $directory) {
            if (is_dir($directory)) {
                foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
                    if ($file->isFile() && $file->getMTime() < $orphanedBefore) {
                        File::delete($file->getPathname());
                    }
                }
            }
        }
    }
}
