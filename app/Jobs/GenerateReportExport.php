<?php

namespace App\Jobs;

use App\Exports\AuditTrailExport;
use App\Exports\ReportSnapshot;
use App\Exports\ShipmentReportExport;
use App\Exports\StreamingWorkbook;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\AuditTrailActivities;
use App\Services\FeatureAccessService;
use App\Services\ReportExports;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class GenerateReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = ReportExports::TIMEOUT;
    public bool $failOnTimeout = true;

    public function __construct(public readonly string $reportId, public readonly int $attempt) {}

    public function handle(ReportExports $exports, StreamingWorkbook $workbook): void
    {
        $query = ReportExport::whereKey($this->reportId)->where('attempt', $this->attempt);
        if ((clone $query)->where('status', 'queued')->where('expires_at', '>', now())
            ->update(['status' => 'running', 'expires_at' => now()->addSeconds(ReportExports::TIMEOUT + 120)]) !== 1) {
            return;
        }

        $report = $query->firstOrFail();
        $user = User::find($report->user_id);
        $permission = $report->kind === 'audit' ? 'audit.export' : 'reports.withdrawal.export';
        if (! app(FeatureAccessService::class)->allowsRoute($user, $permission)) {
            $this->failed(new RuntimeException('Report access unavailable'));
            return;
        }

        $exports->pulse(ReportExports::TIMEOUT + 30);
        File::ensureDirectoryExists($exports->directory(), 0700);
        $path = $exports->path($report);
        $temporary = $path.'.part';

        try {
            $sheets = $report->kind === 'audit'
                ? [(new AuditTrailExport)->stream(app(AuditTrailActivities::class)->exportQuery($report->filters), $report->filters['q'] !== '')]
                : (new ShipmentReportExport($report->filters))->stream();

            ReportSnapshot::read(fn () => $workbook->write($temporary, $sheets));
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Could not publish completed report');
            }
            if ($query->where('status', 'running')->update(['status' => 'ready', 'expires_at' => now()->addDay()]) !== 1) {
                File::delete($path);
            }
        } catch (Throwable $error) {
            File::delete([$temporary, $path]);
            // Do not persist SQL bindings, filters, or worksheet cells in failed_jobs.
            Log::warning('Report export failed', ['report' => $this->reportId, 'attempt' => $this->attempt,
                'error_type' => $error::class]);
            $this->failed(new RuntimeException('Report generation failed'));
        }
    }

    public function failed(?Throwable $error): void
    {
        ReportExport::whereKey($this->reportId)->where('attempt', $this->attempt)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'expires_at' => now()->addDay()]);
    }
}
