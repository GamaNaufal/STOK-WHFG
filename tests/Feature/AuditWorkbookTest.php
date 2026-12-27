<?php

namespace Tests\Feature;

use App\Models\{AuditLog, ReportExport, User};
use App\Services\{AuditService, AuditTrailActivities, ReportExports};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

final class AuditWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private array $books = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['name' => 'Supervisor uji', 'role' => 'admin']);
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        foreach ($this->books as $book) {
            $book->disconnectWorksheets();
        }
        parent::tearDown();
    }

    private function download(array $filters = []): Spreadsheet
    {
        $response = $this->get(route('audit.export', $filters))->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        try {
            return $this->books[] = IOFactory::load($file);
        } finally {
            File::delete($file);
        }
    }

    private function rows(Spreadsheet $book, string $name): array
    {
        $sheet = $book->getSheetByName($name);
        $this->assertNotNull($sheet);
        $rows = $sheet->toArray(null, false, false);
        $headings = array_shift($rows);

        return array_map(fn ($row) => array_combine($headings, $row), $rows);
    }

    public function test_fifo_uses_the_selection_before_the_filter_period_without_counting_it_as_another_activity(): void
    {
        $rows = [];
        foreach ([70, 40, 30, 30] as $i => $qty) {
            $rows[] = ['box_id' => $i + 1, 'box_number' => '0000000'.($i + 1), 'identity_cycle' => 1,
                'part_number' => '001-A', 'stored_at' => '2026-10-0'.($i + 1).' 08:10:00', 'pcs_quantity' => $qty,
                'assigned' => false, 'remaining' => $i === 3 ? 30 : 60,
                'decision' => ['oversize', 'combination', 'selected', 'selected'][$i]];
        }
        $base = ['delivery_order_id' => 4, 'customer_name' => 'Contoh'];
        $start = AuditService::record('delivery_pick', 'started', 'DeliveryPickSession', 90, $this->owner->id, [], $base + [
            'box_count' => 2, 'fifo' => [['part_number' => '001-A', 'eligible' => 5, 'compared' => 4, 'required' => 60, 'rows' => $rows]],
        ]);
        $start->forceFill(['created_at' => '2026-11-01 23:59:00'])->save();
        $out = AuditService::record('stock_withdrawal', 'completed', 'DeliveryPickSession', 90, $this->owner->id, [],
            $base + ['total_box_quantity' => 2, 'total_pcs_quantity' => 60, 'boxes' => array_reverse(array_slice($rows, 2))]);
        $done = AuditService::record('delivery_pick', 'completed', 'DeliveryPickSession', 90, $this->owner->id, [], $base + ['box_count' => 2]);
        AuditLog::whereKey([$out->id, $done->id])->update(['created_at' => '2026-11-02 00:02:00']);
        AuditService::record('stock_withdrawal', 'reversed', 'DeliveryPickSession', 90, $this->owner->id, [], $base);
        $filters = ['scope' => 'domestic', 'process' => 'withdrawal', 'event' => 'out', 'user_id' => $this->owner->id,
            'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'q' => '00000003', 'page' => 7];
        $book = $this->download($filters);
        $summary = array_column($this->rows($book, '01 Ringkasan'), 'Hasil', 'Informasi');
        $this->assertSame(1, $summary['Total aktivitas']);
        $this->assertSame('Stok keluar', $summary['Aksi']);
        $this->assertSame('00000003', $summary['Kata pencarian']);
        $this->assertSame(2, $summary['Jumlah box']);
        $this->assertSame(60, $summary['Jumlah PCS']);
        $this->assertSame(2, $summary['Catatan audit']);
        $this->assertSame(1, $summary['Dilewati karena kombinasi PCS']);
        $this->assertSame([$out->id, $done->id], array_column($this->rows($book, '07 Referensi Audit'), 'Nomor audit'));
        $this->assertSame(['00000004', '00000003'], array_column($this->rows($book, '03 Rincian Box'), 'ID Box'));
        $fifo = $this->rows($book, '04 Analisis FIFO');
        $this->assertSame(['Dilewati', 'Dilewati', 'Dipilih', 'Dipilih'], array_column($fifo, 'Keputusan'));
        $this->assertStringContainsString('melebihi sisa 60', $fifo[0]['Alasan sistem']);
        $this->assertStringContainsString('sisa 20 PCS', $fifo[1]['Alasan sistem']);
        $this->assertStringContainsString('box utuh', $fifo[2]['Alasan sistem']);
        $this->assertSame([60, 60, 30, 0], array_column($fifo, 'Sisa sesudah (PCS)'));
        $this->assertSame('ID Box cocok', $fifo[2]['Kaitan pencarian']);
        $this->assertSame($start->id, $fifo[2]['Nomor audit bukti']);
        $this->assertSame('2026-10-03', Date::excelToDateTimeObject($fifo[2]['Tanggal FIFO'])->format('Y-m-d'));
        $this->assertSame('A2', $book->getSheetByName('04 Analisis FIFO')->getFreezePane());
    }

    public function test_older_free_stock_can_be_skipped_for_allocated_boxes_and_legacy_history_stays_visible(): void
    {
        $base = ['delivery_order_id' => 5, 'box_count' => 1];
        $common = ['identity_cycle' => 1, 'pcs_quantity' => 60];
        $rows = [
            $common + ['box_id' => 15, 'box_number' => '00000015', 'stored_at' => '2026-10-02 08:00:00',
                'assigned' => true, 'decision' => 'selected', 'remaining' => 60],
            $common + ['box_id' => 12, 'box_number' => '00000012', 'stored_at' => '2026-10-01 08:00:00',
                'assigned' => false, 'decision' => 'assignment', 'remaining' => 0],
        ];
        $line = ['part_number' => '001-A', 'eligible' => 2, 'compared' => 2, 'required' => 60, 'rows' => $rows];
        AuditService::record('delivery_pick', 'started', 'DeliveryPickSession', 91, null, [], $base + ['fifo' => [$line]]);
        AuditService::record('stock_withdrawal', 'completed', 'DeliveryPickSession', 89, null, [], [
            'delivery_order_id' => 3, 'boxes' => [['box_number' => '00000012', 'part_number' => '001-A']],
        ]);

        $book = $this->download(['process' => 'picking', 'event' => 'start']);
        $fifo = $this->rows($book, '04 Analisis FIFO');
        $this->assertSame(['Dipilih', 'Dilewati'], array_column($fifo, 'Keputusan'));
        $this->assertStringContainsString('Alokasi DO didahulukan', $fifo[0]['Alasan sistem']);
        $this->assertStringContainsString('terpenuhi oleh alokasi DO', $fifo[1]['Alasan sistem']);
        $this->assertGreaterThan($fifo[1]['Tanggal FIFO'], $fifo[0]['Tanggal FIFO']);
        $this->assertNull($book->getSheetByName('03 Rincian Box'));
        $legacy = $this->download(['process' => 'withdrawal']);
        $this->assertSame('Data pembanding terbatas', $this->rows($legacy, '02 Daftar Aktivitas')[0]['Pemeriksaan']);
        $this->assertSame('Tidak tercatat', $this->rows($legacy, '03 Rincian Box')[0]['Tanggal FIFO']);
        $this->assertStringContainsString('tidak memuat pembanding', $this->rows($legacy, '04 Analisis FIFO')[0]['Alasan sistem']);
    }

    public function test_batch_is_complete_across_date_boundary_with_and_without_search_and_in_queue(): void
    {
        $a = AuditService::record('other', 'pallet_deleted_by_stock_view', 'Pallet', 8, null,
            ['pallet_number' => 'PL-08'], ['batch_reference' => 'batch-101']);
        $b = AuditService::record('other', 'box_deleted_by_stock_view', 'Box', 45, $this->owner->id,
            ['box_number' => '00001234', 'pcs_quantity' => 12], ['batch_reference' => 'batch-101']);
        AuditLog::whereKey($a->id)->update(['created_at' => '2026-12-01 23:59:59']);
        AuditLog::whereKey($b->id)->update(['created_at' => '2026-12-02 00:00:01']);
        AuditService::record('other', 'box_deleted_by_stock_view', 'Box', 46, $this->owner->id, [], ['batch_reference' => 'unrelated']);
        $filters = ['process' => 'correction', 'event' => 'delete_pallet', 'user_id' => 'system', 'end_date' => '2026-12-01'];
        foreach ([$filters, $filters + ['q' => '00001234'], $filters + ['q' => '#'.$b->id]] as $criteria) {
            $service = app(AuditTrailActivities::class);
            $this->assertSame(1, $service->paginateSource($criteria)->total());
            $book = $this->download($criteria);
            $this->assertCount(1, $this->rows($book, '02 Daftar Aktivitas'));
            $refs = $this->rows($book, '07 Referensi Audit');
            $this->assertSame([$a->id, $b->id], array_column($refs, 'Nomor audit'));
            $this->assertSame(isset($criteria['q']) ? ['Cocok filter lainnya', 'Cocok kata pencarian']
                : ['Dalam filter', 'Konteks satu kegiatan'], array_column($refs, 'Kaitan filter'));
            $this->assertNull($book->getSheetByName('04 Analisis FIFO'));
        }

        config(['queue.report_exports_enabled' => true]);
        $exports = app(ReportExports::class);
        $exports->pulse();
        $this->post(route('audit.jobs.start.export', $criteria))->assertRedirect();
        $report = ReportExport::sole();
        $this->artisan('reports:export-work', ['--once' => true])->assertSuccessful();
        try {
            $this->assertSame('ready', $report->fresh()->status);
            $queued = $this->books[] = IOFactory::load($exports->path($report));
            $this->assertSame($book->getSheetNames(), $queued->getSheetNames());
            foreach (array_slice($book->getSheetNames(), 1) as $name) {
                $this->assertSame($this->rows($book, $name), $this->rows($queued, $name));
            }
        } finally {
            File::delete($exports->path($report));
        }
    }

    public function test_changes_opname_and_permissions_have_relevant_tabs_without_exposing_private_fields(): void
    {
        AuditService::record('stock_opname', 'completed', 'StockOpnameSession', 4, $this->owner->id, [], [
            'reference' => 'SO-04', 'present' => 90, 'found' => 88, 'missing' => 2, 'duplicates' => 3, 'ng' => 1,
        ]);
        AuditService::record('other', 'box_updated_by_admin_warehouse', 'Box', 5, $this->owner->id,
            ['box_number' => '00000200', 'pcs_quantity' => 1200, 'stored_at' => '2026-10-12 07:00:00'],
            ['box_number' => '00000200', 'pcs_quantity' => 1150, 'stored_at' => '2026-10-10 07:00:00', 'reason' => '=unsafe']);
        AuditService::record('role_feature_access', 'updated', 'RoleFeatureAccess', 3, $this->owner->id,
            ['permissions' => ['stock_input']], ['permissions' => ['audit_download'], 'password' => 'SECRET-001']);
        $book = $this->download(['process' => 'opname']);
        $this->assertSame(['01 Ringkasan', '02 Daftar Aktivitas', '06 Rincian Proses', '07 Referensi Audit'], $book->getSheetNames());
        $summary = array_column($this->rows($book, '01 Ringkasan'), 'Hasil', 'Informasi');
        $this->assertSame(88, $summary['Box ditemukan']);
        $this->assertSame(2, $summary['Box belum ditemukan']);
        $this->assertSame(3, $summary['Scan duplikat']);
        $book = $this->download(['quick_filter' => 'box_edit']);
        $changes = $this->rows($book, '05 Perubahan Data');
        $this->assertEqualsCanonicalizing([-50, -2], array_column($changes, 'Selisih'));
        $byUnit = array_column($changes, null, 'Satuan');
        $this->assertSame('Perubahan jumlah -50 PCS', $byUnit['PCS']['Dampak']);
        $this->assertSame('2026-10-10 07:00', Date::excelToDateTimeObject($byUnit['hari']['Sesudah'])->format('Y-m-d H:i'));
        $this->assertSame(DataType::TYPE_INLINE, $book->getSheetByName('05 Perubahan Data')->getCell('K2')->getDataType());
        $access = $this->download(['process' => 'admin']);
        $this->assertNull($access->getSheetByName('03 Rincian Box'));
        $this->assertCount(2, $this->rows($access, '05 Perubahan Data'));
        foreach ($access->getSheetNames() as $name) {
            $this->assertStringNotContainsString('SECRET-001', json_encode($this->rows($access, $name)));
        }
    }

    public function test_export_box_uses_the_exact_reservation_and_legacy_records_remain_unverified(): void
    {
        $data = ['box_number' => '00000567', 'part_number' => 'P-X', 'identity_cycle' => 3, 'box_id' => 15,
            'pcs_quantity' => 20, 'first_received_at' => '2026-01-11 08:12:00'];
        $allocation = AuditService::record('export_stock_reservation', 'reserved', 'ExportStockBox', 15, null, [],
            $data + ['delivery_id' => 8, 'commitment_id' => 21, 'selection_mode' => 'automatic', 'allocation_position' => 2,
                'automatic_stock_source' => 'customer_then_general', 'required_boxes' => 3, 'required_pcs_per_box' => 20]);
        AuditService::record('export_fulfillment', 'completed', 'ExportDeliveryPlan', 8, null, [
            'boxes' => [$data + ['commitment_id' => 21]], 'items' => [['part_number' => 'P-X', 'pcs_quantity' => 20]],
        ], ['plan_code' => 'RD-08', 'total_boxes' => 1]);
        AuditService::record('export_fulfillment', 'completed', 'ExportDeliveryPlan', 9, null, ['boxes' => [$data]], ['plan_code' => 'RD-09']);
        $book = $this->download(['process' => 'withdrawal', 'event' => 'out', 'scope' => 'export']);
        $fifo = array_column($this->rows($book, '04 Analisis FIFO'), null, 'Referensi');
        $this->assertSame('Dipilih', $fifo['RD-08']['Keputusan']);
        $this->assertSame(3, $fifo['RD-08']['Target per part di pallet RD (box)']);
        $this->assertSame(20, $fifo['RD-08']['Target PCS per box']);
        $this->assertSame($allocation->id, $fifo['RD-08']['Nomor audit bukti']);
        $this->assertStringContainsString('customer didahulukan', $fifo['RD-08']['Alasan sistem']);
        $this->assertSame('Tidak tercatat', $fifo['RD-09']['Keputusan']);
        $this->assertNull($fifo['RD-09']['Nomor audit bukti']);
        $this->assertCount(2, $this->rows($book, '07 Referensi Audit'));
    }
}
