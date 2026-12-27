<?php

namespace Tests\Feature;

use App\Exports\Sheets\StockOpnameSheet;
use App\Exports\StreamingWorkbook;
use App\Models\AuditLog;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\ReportExports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class StreamingReportExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_sheet_overflow_preserves_rows_text_and_numbers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'workbook-test-');
        try {
            $opname = new StockOpnameSheet('Opname', ['ID Box', 'Waktu'], [
                ['000001', 46000.5], ['000002', 46001.5], ['000003', 46002.5],
            ], dateRanges: ['B']);
            (new StreamingWorkbook)->write($path, [[
                'title' => 'Sheet', 'headings' => ['Barcode', 'Qty', 'Catatan'], 'autofilter' => true,
                'rows' => [['000001', 0, '=1+1'], ['000002', 0.25, 'Teks & <tag>'], ['000003', 12, 'Unicode 日本語']],
            ], $opname->stream()], 3);
            $book = IOFactory::load($path);
            $this->assertSame(['Sheet', 'Sheet 2', 'Opname', 'Opname 2'], $book->getSheetNames());
            $first = $book->getSheet(0);
            $tail = $book->getSheet(1);
            $this->assertSame('A1:C3', $first->getAutoFilter()->getRange());
            $this->assertSame('A2', $tail->getFreezePane());
            $this->assertSame('000001', (string) $first->getCell('A2')->getValue());
            $this->assertSame('=1+1', (string) $first->getCell('C2')->getValue());
            $this->assertSame(DataType::TYPE_INLINE, $first->getCell('C2')->getDataType());
            $this->assertSame(0.25, $first->getCell('B3')->getValue());
            $this->assertSame('Teks & <tag>', (string) $first->getCell('C3')->getValue());
            $this->assertSame('000003', (string) $tail->getCell('A2')->getValue());
            $this->assertSame(12, $tail->getCell('B2')->getValue());
            $this->assertSame('Unicode 日本語', (string) $tail->getCell('C2')->getValue());
            $this->assertSame('dd/mm/yyyy hh:mm:ss', $book->getSheet(3)->getStyle('B2')->getNumberFormat()->getFormatCode());
            $this->assertSame(46002.5, $book->getSheet(3)->getCell('B2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            File::delete($path);
        }
    }

    public function test_failed_stream_does_not_leave_a_partial_workbook_or_sheet(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'whfg-test-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'incomplete.xlsx';
        $rows = (function () {
            yield ['000001'];
            throw new \RuntimeException('Simulated data read failure');
        })();
        try {
            (new StreamingWorkbook)->write($path, [['title' => 'Test', 'headings' => ['Box'], 'rows' => $rows]]);
            $this->fail('Expected the stream to fail');
        } catch (\RuntimeException $error) {
            $this->assertSame('Simulated data read failure', $error->getMessage());
            $this->assertSame([], iterator_to_array(new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS)));
        } finally {
            rmdir($directory);
        }
    }

    public function test_audit_export_preserves_timestamp_ties_across_batches_and_expanded_boxes(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        foreach (range(1, 502) as $index) {
            AuditLog::create(['type' => 'stock_withdrawal', 'action' => 'completed', 'description' => 'row-'.$index,
                'new_values' => json_encode(['boxes' => [
                    ['part_number' => '0012', 'pcs_quantity' => 3], ['part_number' => '=SECOND', 'pcs_quantity' => 4],
                ]])]);
        }
        AuditLog::query()->update(['created_at' => '2026-12-01 08:00:00']);
        $response = $this->actingAs($user)->get(route('audit.export'))->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($file);
            $this->assertSame('01 Ringkasan', $book->getActiveSheet()->getTitle());
            $this->assertSame(503, $book->getSheetByName('02 Daftar Aktivitas')->getHighestRow());
            $sheet = $book->getSheetByName('03 Rincian Box');
            $this->assertSame(1005, $sheet->getHighestRow());
            $this->assertSame('row-502', (string) $sheet->getCell('I2')->getValue());
            $this->assertSame('row-2', (string) $sheet->getCell('I1002')->getValue());
            $this->assertSame('row-1', (string) $sheet->getCell('I1004')->getValue());
            $this->assertSame('0012', (string) $sheet->getCell('H1004')->getValue());
            $this->assertSame('=SECOND', (string) $sheet->getCell('H1005')->getValue());
            $this->assertSame(DataType::TYPE_INLINE, $sheet->getCell('H1005')->getDataType());
            $this->assertSame(4, $sheet->getCell('F1005')->getValue());
            $book->disconnectWorksheets();
        } finally {
            File::delete($file);
        }
    }

    public function test_audit_keyword_export_preserves_activity_members_and_empty_sheet(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['needle', 'other member'] as $description) {
            AuditLog::create(['type' => 'other', 'action' => 'box_deleted_by_stock_view', 'description' => $description,
                'new_values' => '{"batch_reference":"same-activity"}']);
        }
        foreach (['needle' => 3, 'not-present' => 1] as $term => $rows) {
            $response = $this->get(route('audit.export', ['q' => $term]))->assertOk();
            $file = $response->baseResponse->getFile()->getPathname();
            try {
                $book = IOFactory::load($file);
                $this->assertSame($rows, $book->getSheetByName('07 Referensi Audit')->getHighestRow());
                $this->assertSame($rows === 3 ? 2 : 1, $book->getSheetByName('02 Daftar Aktivitas')->getHighestRow());
                $this->assertSame($rows === 3 ? 1 : 0, $book->getActiveSheet()->getCell('C2')->getValue());
                $book->disconnectWorksheets();
            } finally {
                File::delete($file);
            }
        }
    }

    public function test_queue_fallback_deduplication_retry_and_private_download(): void
    {
        $this->withoutVite();
        config(['queue.report_exports_enabled' => true]);
        $owner = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'admin']);
        $this->actingAs($owner);
        $start = route('audit.jobs.start.export');
        $this->post($start)->assertServiceUnavailable();
        $exports = app(ReportExports::class);
        $exports->pulse();
        $response = $this->post($start)->assertRedirect();
        $report = ReportExport::sole();
        $status = route('audit.jobs.status.export', $report);
        $download = route('audit.jobs.file.export', $report);
        $response->assertRedirect($status);
        $this->post($start)->assertRedirect($status);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->get($status)->assertOk()->assertSee('menunggu antrean');
        $this->get($download)->assertNotFound();
        $this->actingAs($other)->get($download)->assertNotFound();

        $owner->update(['is_active' => false]);
        $this->artisan('reports:export-work', ['--once' => true])->assertSuccessful();
        $this->assertSame('failed', $report->fresh()->status);
        $owner->update(['is_active' => true]);
        $this->actingAs($owner)->post(route('audit.jobs.retry.export', $report))->assertRedirect($status);
        $this->artisan('reports:export-work', ['--once' => true])->assertSuccessful();
        $report->refresh();
        try {
            $this->assertSame('ready', $report->status);
            $this->assertSame(2, $report->attempt);
            $this->get($status)->assertOk()->assertSee('File siap diunduh');
            $this->get($download)->assertDownload($report->filename());
            $this->get($download)->assertDownload($report->filename());
            $this->actingAs($other)->get($download)->assertNotFound();
            $report->update(['expires_at' => now()->subSecond()]);
            $this->artisan('reports:export-prune')->assertSuccessful();
            $this->assertDatabaseCount('report_exports', 0);
            $this->assertFileDoesNotExist($exports->path($report));
        } finally {
            File::delete($exports->path($report));
        }
    }
}
