<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Box, ExpiredBoxHandling, ExportStockBox, PartSetting, StockOpnameSession, User};
use App\Models\{ExportMasterLocation, MasterLocation, Pallet, StockLocation};
use App\Models\StockOpnameAnnouncement;
use App\Services\ExportStockReceivingService;
use App\Services\PalletNumberService;
use App\Services\StockOpnameService;
use App\Services\StockFreeze;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class StockOpnameTest extends TestCase
{
    use RefreshDatabase;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
    }

    private function local(string $number, array $extra = []): Box
    {
        return Box::create($extra + ['box_number' => $number, 'part_number' => 'OP-A', 'pcs_quantity' => 80,
            'qr_code' => $number, 'user_id' => $this->admin->id]);
    }

    private function export(string $number): ExportStockBox
    {
        $part = PartSetting::firstOrCreate(['part_number' => 'OP-A'], ['qty_box' => 80]);
        return ExportStockBox::create(['box_number' => $number, 'part_setting_id' => $part->id,
            'part_number' => 'OP-A', 'pcs_quantity' => 80, 'state' => 'received',
            'receive_token' => (string) Str::uuid(), 'first_received_at' => now(), 'received_by' => $this->admin->id]);
    }

    private function start(string $scope = 'domestic'): StockOpnameSession
    {
        $base = $scope === 'export' ? 'export.stock-opname' : 'stock-opname';
        if (!StockOpnameSession::where('active_scope', $scope)->exists()) {
            $this->post(route($base.'.announce'), ['delay_minutes' => 1, 'request_token' => (string) Str::uuid()])
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $announcement = StockOpnameAnnouncement::where('scope', $scope)->latest('id')->firstOrFail();
        $this->post(route($base.'.start'), ['request_token' => (string) Str::uuid(), 'announcement_id' => $announcement->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        return StockOpnameSession::where('active_scope', $scope)->sole();
    }

    private function scan(StockOpnameSession $session, string $number, ?string $token = null)
    {
        $base = $session->scope === 'export' ? 'export.stock-opname' : 'stock-opname';
        return $this->postJson(route($base.'.scan', $session), ['box_number' => $number,
            'request_token' => $token ?? (string) Str::uuid(), 'scan_revision' => $session->scan_revision]);
    }

    private function downloadWorkbook(string $base, StockOpnameSession $session, array $query = []): Spreadsheet
    {
        $response = $this->get(route($base.'.export', ['opname' => $session] + $query))
            ->assertOk()->assertDownload('stock-opname-'.$session->code.'.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $path = $response->baseResponse->getFile()->getPathname();
        Cell::setValueBinder(new DefaultValueBinder());
        try {
            $response->assertHeader('Content-Length', (string) filesize($path));
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }

    public function test_pasted_lists_use_normal_scan_outcomes_and_retry_tokens_in_both_scopes(): void
    {
        $local = $this->local('00000001');
        $export = $this->export('00000002');

        foreach (['domestic' => ['stock-opname', $local, $export], 'export' => ['export.stock-opname', $export, $local]] as $scope => [$base, $sameScope, $otherScope]) {
            $session = $this->start($scope);
            $url = route($base.'.scan', $session);
            $this->get(route($base.'.show', $session))->assertOk()->assertSee('Tempel Daftar ID')
                ->assertSee('data-duplicate="'.asset('audio/Duplikat.mp3').'?v='.filemtime(public_path('audio/Duplikat.mp3')).'"', false);
            $entries = array_map(fn ($number) => ['box_number' => $number, 'request_token' => (string) Str::uuid()],
                [$sameScope->box_number, $otherScope->box_number, 'salah', $sameScope->box_number]);

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->postJson($url, ['scans' => $entries, 'tab' => 'ng'])->assertOk()
                    ->assertJsonPath('outcome', 'duplicate')->assertJsonPath('batch_ng', 2)
                    ->assertJsonPath('batch_duplicates', 1)->assertJsonPath('summary.scans', 4)
                    ->assertJsonPath('summary.found', 1)->assertJsonPath('summary.ng', 2);
            }
            $this->assertSame(['ok', 'ng', 'ng', 'duplicate'], $session->scans()->orderBy('id')->pluck('outcome')->all());
            $this->assertSame(array_column($entries, 'box_number'), $session->scans()->orderBy('id')->pluck('input')->all());

            $conflict = ['box_number' => 'ID berbeda', 'request_token' => $entries[0]['request_token']];
            $this->postJson($url, ['scans' => [
                ['box_number' => $sameScope->box_number, 'request_token' => (string) Str::uuid()], $conflict,
            ]])->assertUnprocessable();
            $this->assertSame(4, $session->scans()->count());

            $this->postJson($url, ['scans' => [
                ['box_number' => $sameScope->box_number, 'request_token' => (string) Str::uuid()],
            ]])->assertOk()->assertJsonPath('outcome', 'duplicate')->assertJsonPath('batch_ng', 0)
                ->assertJsonPath('batch_duplicates', 1)->assertJsonPath('summary.ng', 2);

            $this->postJson($url, ['scans' => [$entries[3], $entries[0]]])->assertOk()
                ->assertJsonPath('outcome', 'ok')->assertJsonPath('batch_duplicates', 1)
                ->assertJsonPath('summary.duplicates', 2)->assertJsonPath('summary.scans', 5);

            $this->actingAs(User::factory()->create(['role' => 'supervisi']));
            $this->get(route($base.'.show', $session))->assertOk()->assertDontSee('Tempel Daftar ID');
            $this->postJson($url, ['scans' => $entries])->assertForbidden();
            $this->actingAs($this->admin);
            $this->post(route($base.'.finish', $session), ['confirmed' => 1])->assertRedirect();
            $this->get(route($base.'.show', $session))->assertOk()->assertDontSee('Tempel Daftar ID');
        }
    }

    public function test_excel_contains_every_scan_and_the_final_reconciliation_with_original_snapshots(): void
    {
        $found = $this->local('00000001', ['part_number' => '00123']);
        $this->local('00000002');
        $departed = $this->local('00000003');
        $session = $this->start();
        $this->get(route('stock-opname.show', $session))->assertDontSee('Export Excel');
        $this->get(route('stock-opname.export', $session))->assertNotFound();

        $this->scan($session, $found->box_number)->assertJsonPath('outcome', 'ok');
        $this->scan($session, $found->box_number)->assertJsonPath('outcome', 'duplicate');
        $this->scan($session, '=1+1')->assertJsonPath('outcome', 'ng');
        $this->scan($session, $departed->box_number)->assertJsonPath('outcome', 'ok');
        $service = app(StockOpnameService::class);
        for ($i = 0; $i < 20; $i++) {
            $service->scan($session->id, $found->box_number, (string) Str::uuid(), $this->admin);
        }
        $found->update(['pcs_quantity' => 55]);
        $departed->delete();
        $this->local('00000004');
        $this->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $found->update(['pcs_quantity' => 1]);
        $this->get(route('stock-opname.show', $session))->assertSee('Export Excel')
            ->assertSee(route('stock-opname.export', $session), false);

        $workbook = $this->downloadWorkbook('stock-opname', $session, ['tab' => 'ng', 'q' => 'tidak-ada', 'page' => 2]);
        $this->assertSame(['Ringkasan', 'Semua Scan', 'Rekonsiliasi Box', 'Rekap per Part', 'Scan OK',
            'Scan Error NG', 'Scan Duplikat', 'Belum Terscan', 'Box Sesuai', 'Perubahan Data',
            'Box Masuk', 'Box Keluar dan ID Diganti'], $workbook->getSheetNames());
        $summary = array_column($workbook->getSheet(0)->toArray(formatData: false), 1, 0);
        $this->assertSame('Lokal', $summary['Lingkup']);
        $this->assertSame(24, $summary['Total scan']);
        $this->assertSame(21, $summary['Scan duplikat']);
        $this->assertSame(2, $summary['Scan OK']);
        $this->assertSame(1, $summary['Scan NG']);
        $this->assertSame(2, $summary['Box belum terscan']);
        $this->assertSame('dd/mm/yyyy hh:mm:ss', $workbook->getSheet(0)->getStyle('B22')->getNumberFormat()->getFormatCode());

        $scans = $workbook->getSheet(1);
        $this->assertSame(25, $scans->getHighestDataRow());
        $this->assertSame($this->admin->name, $scans->getCell('C2')->getValue());
        $this->assertSame('00000001', $scans->getCell('D2')->getValue());
        $this->assertSame('@', $scans->getStyle('D2')->getNumberFormat()->getFormatCode());
        $this->assertSame('00123', $scans->getCell('G2')->getValue());
        $this->assertSame(80, $scans->getCell('H2')->getValue());
        $this->assertSame('OK', $scans->getCell('E2')->getValue());
        $this->assertSame('Duplikat', $scans->getCell('E3')->getValue());
        $this->assertSame('=1+1', $scans->getCell('D4')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $scans->getCell('D4')->getDataType());
        $this->assertSame('NG', $scans->getCell('E4')->getValue());
        $this->assertSame('ID Box harus tepat 8 angka.', $scans->getCell('F4')->getValue());
        $this->assertSame('dd/mm/yyyy hh:mm:ss', $scans->getStyle('B2')->getNumberFormat()->getFormatCode());
        $this->assertSame('A1:P25', $scans->getAutoFilter()->getRange());
        $this->assertSame('A2', $scans->getFreezePane());
        $this->assertTrue($scans->getStyle('F2')->getAlignment()->getWrapText());

        $items = $workbook->getSheet(2);
        $this->assertSame(5, $items->getHighestDataRow());
        $this->assertSame('00000001', $items->getCell('A2')->getValue());
        $this->assertSame('Posisi / data berubah', $items->getCell('C2')->getValue());
        $this->assertSame(80, $items->getCell('H2')->getValue());
        $this->assertSame(55, $items->getCell('M2')->getValue());
        $this->assertSame('Belum terscan', $items->getCell('B3')->getValue());
        $this->assertSame('Keluar / ID diganti', $items->getCell('B4')->getValue());
        $this->assertSame('Masuk selama sesi', $items->getCell('C5')->getValue());
        foreach (['Scan OK' => 3, 'Scan Error NG' => 2, 'Scan Duplikat' => 22, 'Belum Terscan' => 3,
            'Box Sesuai' => 2, 'Perubahan Data' => 2, 'Box Masuk' => 2, 'Box Keluar dan ID Diganti' => 2] as $title => $rows) {
            $this->assertSame($rows, $workbook->getSheetByName($title)->getHighestDataRow(), $title);
        }
        $this->assertSame('=1+1', $workbook->getSheetByName('Scan Error NG')->getCell('D2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $workbook->getSheetByName('Scan Error NG')->getCell('D2')->getDataType());
        $partSummary = $workbook->getSheetByName('Rekap per Part');
        $this->assertSame('TOTAL', $partSummary->getCell('A4')->getValue());
        $this->assertSame(3, $partSummary->getCell('D4')->getValue());
        $this->assertSame(240, $partSummary->getCell('E4')->getValue());
        $this->assertSame(3, $partSummary->getCell('F4')->getValue());
        $this->assertSame(215, $partSummary->getCell('G4')->getValue());
        $this->assertSame(55, $partSummary->getCell('I4')->getValue());
        $this->assertSame(160, $partSummary->getCell('K4')->getValue());
        $this->assertSame(1, $partSummary->getCell('P4')->getValue());
        $workbook->disconnectWorksheets();
    }

    public function test_excel_uses_the_same_scope_permissions_and_supports_empty_results(): void
    {
        $this->export('00000009');
        $local = $this->start();
        $export = $this->start('export');
        $this->scan($export, '00000009')->assertJsonPath('outcome', 'ok');
        $this->post(route('stock-opname.finish', $local), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('export.stock-opname.finish', $export), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('export.stock-opname.export', $local))->assertNotFound();
        $this->get(route('stock-opname.export', $export))->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'warehouse_operator']));
        $this->get(route('export.stock-opname.export', $export))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'export_operator']));
        $this->get(route('stock-opname.export', $local))->assertForbidden();
        $this->get(route('export.stock-opname.show', $export))->assertSee(route('export.stock-opname.export', $export), false);
        $workbook = $this->downloadWorkbook('export.stock-opname', $export);
        $this->assertSame('Ekspor', $workbook->getSheet(0)->getCell('B3')->getValue());
        $this->assertSame('00000009', $workbook->getSheet(1)->getCell('D2')->getValue());
        $this->assertSame('00000009', $workbook->getSheet(2)->getCell('A2')->getValue());
        $workbook->disconnectWorksheets();

        $this->actingAs(User::factory()->create(['role' => 'supervisi']));
        $empty = $this->downloadWorkbook('stock-opname', $local);
        $this->assertSame(1, $empty->getSheet(1)->getHighestDataRow());
        $this->assertSame(1, $empty->getSheet(2)->getHighestDataRow());
        $this->assertSame(0, array_column($empty->getSheet(0)->toArray(formatData: false), 1, 0)['Total scan']);
        $empty->disconnectWorksheets();
    }

    public function test_document_numbers_are_recorded_for_both_scopes_and_master_changes_are_not_physical_changes(): void
    {
        $part = PartSetting::create(['part_number' => 'OP-A', 'qty_box' => 80]);
        $part->documentNumbers()->create(['document_number' => 'DOC-001']);
        $part->documentNumbers()->create(['document_number' => '00077']);
        foreach (['domestic' => '00000101', 'export' => '00000102'] as $scope => $number) {
            $box = $scope === 'export' ? $this->export($number) : $this->local($number);
            $service = app(StockOpnameService::class);
            $session = $service->start($scope, (string) Str::uuid(), $this->admin);
            $base = $scope === 'export' ? 'export.stock-opname' : 'stock-opname';
            $this->scan($session, $number)->assertJsonPath('snapshot.document_part_number', 'DOC-001 / 00077');
            $this->get(route($base.'.show', ['opname' => $session, 'tab' => 'all']))->assertOk()
                ->assertSee('Part dokumen DOC-001 / 00077')->assertSee('Label / scan OP-A');
            $original = $session->items()->sole()->initial_snapshot;
            $part->documentNumbers()->delete();
            $part->documentNumbers()->create(['document_number' => 'DOC-AFTER-SCAN']);
            $service->refresh($session->id);
            $item = $session->items()->sole();
            $this->assertSame('unchanged', $item->change_kind);
            $this->assertSame($original, $item->initial_snapshot);
            $this->assertSame(['DOC-AFTER-SCAN'], $item->current_snapshot['document_part_numbers']);
            $this->assertNotNull($item->first_scanned_at);
            $service->finish($session->id, $this->admin);
            $part->documentNumbers()->delete();
            $part->documentNumbers()->create(['document_number' => 'DOC-AFTER-FINISH']);
            $workbook = $this->downloadWorkbook($base, $session->fresh());
            $this->assertSame('DOC-001 / 00077', $workbook->getSheetByName('Semua Scan')->getCell('G2')->getValue());
            $this->assertSame('DOC-001 / 00077', $workbook->getSheetByName('Rekonsiliasi Box')->getCell('G2')->getValue());
            $this->assertSame('DOC-AFTER-SCAN', $workbook->getSheetByName('Rekonsiliasi Box')->getCell('L2')->getValue());
            $this->assertSame('OP-A', $workbook->getSheetByName('Semua Scan')->getCell('N2')->getValue());
            $this->assertSame(1, $workbook->getSheetByName('Rekap per Part')->getCell('D2')->getValue());
            $this->assertSame(1, $workbook->getSheetByName('Rekap per Part')->getCell('F2')->getValue());
            $this->assertSame(80, $workbook->getSheetByName('Rekap per Part')->getCell('I2')->getValue());
            $workbook->disconnectWorksheets();
            $part->documentNumbers()->delete();
            $part->documentNumbers()->create(['document_number' => 'DOC-001']);
            $part->documentNumbers()->create(['document_number' => '00077']);
            $box->delete();
        }
    }

    public function test_old_results_use_current_master_mappings_without_updating_saved_results(): void
    {
        $part = PartSetting::create(['part_number' => 'OP-A', 'qty_box' => 80]);
        $part->documentNumbers()->create(['document_number' => 'DOC-OLD']);
        foreach (['domestic' => '00000201', 'export' => '00000202'] as $scope => $number) {
            $scope === 'export' ? $this->export($number) : $this->local($number);
            $session = $this->start($scope);
            $this->scan($session, $number)->assertOk();
            app(StockOpnameService::class)->finish($session->id, $this->admin);
            // A finished session written before document mappings existed.
            $item = $session->items()->sole();
            $old = $item->initial_snapshot;
            unset($old['document_part_numbers'], $old['document_part_mapping']);
            $item->update(['initial_snapshot' => $old, 'current_snapshot' => $old]);
            $session->scans()->update(['snapshot' => json_encode($old)]);
            $part->documentNumbers()->delete();
            $part->documentNumbers()->create(['document_number' => 'DOC-CURRENT']);
            $before = [
                'session' => $session->fresh()->getAttributes(),
                'item' => $item->fresh()->getAttributes(),
                'scan' => $session->scans()->sole()->getAttributes(),
            ];
            $base = $scope === 'export' ? 'export.stock-opname' : 'stock-opname';
            $this->get(route($base.'.show', ['opname' => $session, 'tab' => 'all']))->assertOk()
                ->assertSee('Part dokumen DOC-CURRENT')->assertSee('Pemetaan Master Part saat ini');
            $workbook = $this->downloadWorkbook($base, $session->fresh());
            $this->assertSame('DOC-CURRENT', $workbook->getSheetByName('Semua Scan')->getCell('G2')->getValue());
            $this->assertSame('DOC-CURRENT', $workbook->getSheetByName('Rekonsiliasi Box')->getCell('L2')->getValue());
            $this->assertSame('Pemetaan Master Part saat ini', $workbook->getSheetByName('Semua Scan')->getCell('O2')->getValue());
            $workbook->disconnectWorksheets();
            $this->assertSame($before, [
                'session' => $session->fresh()->getAttributes(),
                'item' => $item->fresh()->getAttributes(),
                'scan' => $session->scans()->sole()->getAttributes(),
            ]);
            // The same old session reflects a later mapping with the same explicit provenance.
            $part->documentNumbers()->delete();
            $part->documentNumbers()->create(['document_number' => 'DOC-NEWEST']);
            $this->get(route($base.'.show', ['opname' => $session, 'tab' => 'scans']))->assertOk()->assertSee('Part dokumen DOC-NEWEST');
            $scope === 'export' ? ExportStockBox::where('box_number', $number)->delete() : Box::where('box_number', $number)->delete();
        }
    }

    public function test_same_number_and_unmapped_parts_are_explicit_and_document_codes_remain_excel_text(): void
    {
        $part = PartSetting::create(['part_number' => 'OP-A', 'qty_box' => 80]);
        $part->documentNumbers()->create(['document_number' => '=DOC(1)']);
        $part->documentNumbers()->create(['document_number' => '000123']);
        $this->local('00000301');
        $same = PartSetting::create(['part_number' => 'SAME-PART', 'qty_box' => 80]);
        $this->local('00000302', ['part_number' => $same->part_number]);
        $this->local('00000303', ['part_number' => 'NO-MASTER']);
        $session = $this->start();
        $this->scan($session, '00000301')->assertJsonPath('snapshot.document_part_number', '=DOC(1) / 000123');
        $this->scan($session, '00000302')->assertJsonPath('snapshot.document_part_number', 'SAME-PART')
            ->assertJsonPath('snapshot.document_part_mapping', 'same_as_label');
        $this->scan($session, '00000303')->assertJsonPath('snapshot.document_part_number', 'NO-MASTER')
            ->assertJsonPath('snapshot.document_part_mapping', 'unmapped');
        app(StockOpnameService::class)->finish($session->id, $this->admin);
        $workbook = $this->downloadWorkbook('stock-opname', $session->fresh());
        foreach (['Semua Scan', 'Scan OK'] as $title) {
            $this->assertSame('=DOC(1) / 000123', $workbook->getSheetByName($title)->getCell('G2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $workbook->getSheetByName($title)->getCell('G2')->getDataType());
            $this->assertStringContainsString('master belum tersedia', $workbook->getSheetByName($title)->getCell('O4')->getValue());
        }
        $workbook->disconnectWorksheets();
        $newMaster = PartSetting::create(['part_number' => 'NO-MASTER', 'qty_box' => 80]);
        $newMaster->documentNumbers()->create(['document_number' => 'DOC-NOW-MAPPED']);
        $original = $session->items()->where('box_number', '00000303')->sole()->getAttributes();
        $this->get(route('stock-opname.show', ['opname' => $session, 'tab' => 'all']))->assertOk()
            ->assertSee('Part dokumen DOC-NOW-MAPPED')->assertSee('Pemetaan Master Part saat ini');
        $this->assertSame($original, $session->items()->where('box_number', '00000303')->sole()->getAttributes());
    }

    public function test_excel_includes_every_chunk_and_preserves_one_part_group_for_multiple_document_numbers(): void
    {
        $session = $this->start();
        app(StockOpnameService::class)->finish($session->id, $this->admin);
        $part = PartSetting::create(['part_number' => '00017', 'qty_box' => 80]);
        $part->documentNumbers()->create(['document_number' => 'DOC-A']);
        $part->documentNumbers()->create(['document_number' => 'DOC-B']);
        $items = [];
        for ($i = 1; $i <= 501; $i++) {
            $number = str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $snapshot = json_encode(['id' => $i, 'box_number' => $number, 'part_number' => '00017', 'pcs_quantity' => 80,
                'pallet' => 'P1', 'location' => 'L1', 'status' => 'active', 'present' => true, 'reason' => '']);
            $items[] = ['stock_opname_session_id' => $session->id, 'box_number' => $number,
                'initial_snapshot' => $snapshot, 'current_snapshot' => $snapshot, 'present' => true, 'change_kind' => 'unchanged'];
        }
        foreach (array_chunk($items, 100) as $chunk) \Illuminate\Support\Facades\DB::table('stock_opname_items')->insert($chunk);
        $workbook = $this->downloadWorkbook('stock-opname', $session->fresh(), ['q' => 'does-not-match', 'page' => 3]);
        $this->assertSame(502, $workbook->getSheetByName('Rekonsiliasi Box')->getHighestDataRow());
        $this->assertSame('00000501', $workbook->getSheetByName('Rekonsiliasi Box')->getCell('A502')->getValue());
        $this->assertSame('DOC-A / DOC-B', $workbook->getSheetByName('Belum Terscan')->getCell('L502')->getValue());
        $this->assertSame(3, $workbook->getSheetByName('Rekap per Part')->getHighestDataRow());
        $this->assertSame('00017', $workbook->getSheetByName('Rekap per Part')->getCell('B2')->getValue());
        $this->assertSame(501, $workbook->getSheetByName('Rekap per Part')->getCell('J2')->getValue());
        $this->assertSame(40080, $workbook->getSheetByName('Rekap per Part')->getCell('K2')->getValue());
        $workbook->disconnectWorksheets();
    }

    public function test_receipts_that_leave_and_legacy_active_sessions_keep_consistent_recap_counts(): void
    {
        $this->local('00000401');
        $service = app(StockOpnameService::class);
        $session = $service->start('domestic', (string) Str::uuid(), $this->admin);
        $service->scan($session->id, '00000401', (string) Str::uuid(), $this->admin);
        $item = $session->items()->sole();
        $old = $item->initial_snapshot;
        unset($old['document_part_numbers'], $old['document_part_mapping']);
        $item->update(['initial_snapshot' => $old, 'current_snapshot' => $old]);
        $service->refresh($session->id);
        $this->assertSame('unchanged', $item->fresh()->change_kind);
        $this->assertNotNull($item->fresh()->first_scanned_at);
        $this->local('00000402')->delete();
        $service->finish($session->id, $this->admin);
        $workbook = $this->downloadWorkbook('stock-opname', $session->fresh());
        $this->assertSame('00000402', $workbook->getSheetByName('Box Masuk')->getCell('A2')->getValue());
        $this->assertSame('00000402', $workbook->getSheetByName('Box Keluar dan ID Diganti')->getCell('A2')->getValue());
        $part = $workbook->getSheetByName('Rekap per Part');
        $this->assertSame(1, $part->getCell('D2')->getValue());
        $this->assertSame(1, $part->getCell('F2')->getValue());
        $this->assertSame(1, $part->getCell('H2')->getValue());
        $this->assertSame(1, $part->getCell('L2')->getValue());
        $this->assertSame(1, $part->getCell('N2')->getValue());
        $this->assertSame(0, $part->getCell('P2')->getValue());
        $workbook->disconnectWorksheets();
    }

    public function test_scopes_have_separate_single_active_sessions_and_start_is_idempotent(): void
    {
        $this->local('00000001');
        $this->export('00000002');
        $local = $this->start();
        $this->assertSame($local->id, $this->start()->id);
        $export = $this->start('export');
        $this->assertSame(2, StockOpnameSession::where('status', 'active')->count());
        $this->assertSame(['00000001'], $local->items()->pluck('box_number')->all());
        $this->assertSame(['00000002'], $export->items()->pluck('box_number')->all());
        $this->get(route('stock-opname.show', $local))->assertOk()->assertSee('data-opname-scan', false)->assertSee('audio/OK.mp3', false)->assertSee('audio/NG.mp3', false);
        $this->get(route('export.stock-opname.show', $local))->assertNotFound();
        $this->postJson(route('export.stock-opname.scan', $local), ['box_number' => '00000001', 'request_token' => (string) Str::uuid()])->assertNotFound();
        $this->scan($local, '00000002')->assertOk()->assertJsonPath('outcome', 'ng')->assertJsonPath('message', 'ID Box terdaftar pada lingkup Ekspor.');
        $this->scan($export, '00000001')->assertOk()->assertJsonPath('outcome', 'ng');
        $this->assertDatabaseCount('stock_opname_items', 2);
    }

    public function test_ok_duplicate_ng_invalid_and_retry_attempts_preserve_unique_counts(): void
    {
        $box = $this->local('00123456');
        $session = $this->start();
        $token = (string) Str::uuid();
        $this->scan($session, $box->box_number, $token)->assertOk()->assertJsonPath('outcome', 'ok')->assertJsonPath('summary.found', 1);
        $this->scan($session, $box->box_number, $token)->assertOk()->assertJsonPath('outcome', 'ok')->assertJsonPath('summary.scans', 1);
        $this->scan($session, $box->box_number)->assertOk()->assertJsonPath('outcome', 'duplicate')->assertJsonPath('summary.duplicates', 1);
        $this->scan($session, '123')->assertOk()->assertJsonPath('outcome', 'ng');
        $this->scan($session, '99999999')->assertOk()->assertJsonPath('outcome', 'ng')->assertJsonPath('summary.ng', 2)->assertJsonPath('summary.found', 1);
        $this->scan($session, '99999999', $token)->assertUnprocessable();
        $this->assertDatabaseCount('stock_opname_scans', 4);
        $this->assertDatabaseCount('boxes', 1);
        $this->assertSame(80, $box->fresh()->pcs_quantity);
        $this->getJson(route('stock-opname.show', ['opname' => $session, 'tab' => 'ng']))->assertOk()
            ->assertJsonPath('summary.ng', 2)->assertJsonStructure(['html']);
        $box->forceDelete();
        $this->scan($session, '00123456')->assertOk()->assertJsonPath('outcome', 'ng')
            ->assertJsonPath('summary.departed', 1)->assertJsonPath('summary.missing', 0);
    }

    public function test_legacy_box_numbers_are_preserved_in_baseline_and_reconciliation(): void
    {
        $legacy = $this->local('010000001');
        $standard = $this->local('01000000');
        $session = $this->start();
        $legacyItem = $session->items()->where('box_number', $legacy->box_number)->sole();
        $this->assertSame('010000001', $legacyItem->initial_snapshot['box_number']);
        $this->assertSame('010000001', $legacyItem->current_snapshot['box_number']);
        $this->scan($session, $legacy->box_number)->assertOk()->assertJsonPath('outcome', 'ng');
        $this->scan($session, $standard->box_number)->assertOk()->assertJsonPath('outcome', 'ok');

        $arrival = $this->local('LEGACY-ARRIVAL-00001');
        $this->post(route('stock-opname.refresh', $session))->assertRedirect()->assertSessionHasNoErrors();
        $arrivalItem = $session->items()->where('box_number', $arrival->box_number)->sole();
        $this->assertNull($arrivalItem->initial_snapshot);
        $this->assertSame($arrival->box_number, $arrivalItem->current_snapshot['box_number']);

        $this->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3, $session->fresh()->summary['present']);
        $this->assertSame(2, $session->fresh()->summary['missing']);
        $this->assertSame($legacy->box_number, $legacy->fresh()->box_number);
    }

    public function test_scanned_pallet_cannot_move_until_final_results_are_saved(): void
    {
        $box = $this->local('00000001');
        $pallet = Pallet::create(['pallet_number' => 'PLT-001']);
        $pallet->boxes()->attach($box->id);
        $source = MasterLocation::create(['code' => 'A-01', 'is_occupied' => true, 'current_pallet_id' => $pallet->id]);
        $target = MasterLocation::create(['code' => 'B-05', 'is_occupied' => false]);
        $location = StockLocation::create(['pallet_id' => $pallet->id, 'master_location_id' => $source->id,
            'warehouse_location' => $source->code, 'stored_at' => now()]);
        $move = ['pallet_id' => $pallet->id, 'location_id' => $target->id];
        $this->get(route('stock-opname.index'))->assertOk()->assertSee('Jadwalkan Stock Opname')->assertSee('stok Lokal dikunci');
        $session = $this->start();
        $this->scan($session, $box->box_number)->assertOk()->assertJsonPath('outcome', 'ok');
        $this->get(route('stock-view.index'))->assertOk()->assertDontSee('Tunda penerimaan, pemindahan fisik');
        $this->get(route('reports.stock-input'))->assertOk();
        $this->get(route('users.index'))->assertOk();
        $this->post(route('stock-opname.refresh', $session))->assertRedirect();
        $this->postJson(route('move-pallet.store'), $move)->assertUnprocessable()
            ->assertJsonValidationErrors('stock_opname')->assertSee($session->code);
        $this->post(route('merge-pallet.store'))->assertRedirect()->assertSessionHas('error');
        $this->deleteJson(route('stock-view.box-delete', $box))->assertJsonValidationErrors('stock_opname');
        $this->artisan('locations:sync')->assertExitCode(1);
        $this->assertSame('A-01', $location->fresh()->warehouse_location);
        $this->assertFalse($target->fresh()->is_occupied);
        $this->assertFalse($box->fresh()->trashed());
        $this->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertRedirect();
        $this->postJson(route('move-pallet.store'), $move)->assertOk();
        $this->assertSame('B-05', $location->fresh()->warehouse_location);
        $this->assertSame('A-01', $session->items()->sole()->current_snapshot['location']);
    }

    public function test_freezes_are_independent_and_cover_direct_inventory_transactions(): void
    {
        $box = $this->export('10000001');
        $location = ExportMasterLocation::create(['code' => 'EX-01']);
        $place = ['revision' => $box->fresh()->revision, 'request_token' => (string) Str::uuid(),
            'destination' => 'location:'.$location->id, 'box_limit' => 1];
        $local = $this->start();
        $this->postJson(route('stock-input.scan-barcode'), ['barcode' => '20000001'])
            ->assertJsonValidationErrors('stock_opname')->assertSessionMissing('pending_box');
        $this->post(route('stock-input.store'), [], ['X-CSRF-TOKEN' => 'test'])
            ->assertUnprocessable()->assertJsonValidationErrors('stock_opname');
        try {
            app(PalletNumberService::class)->create();
            $this->fail('Pembuatan pallet harus ditolak.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('stock_opname', $error->errors());
        }
        $service = app(ExportStockReceivingService::class);
        $receipt = ['box_number' => '10000002', 'part_number' => 'OP-A', 'receive_token' => (string) Str::uuid()];
        $this->assertSame('received', $service->receive($receipt, $this->admin)->state);
        $export = $this->start('export');
        $this->getJson(route('stock-opname-notices'))->assertOk()->assertJsonPath('activeSessions.0.scope', 'domestic')
            ->assertJsonPath('activeSessions.1.scope', 'export');
        $this->scan($export, $box->box_number)->assertJsonPath('outcome', 'ok');
        $this->post(route('stock-opname.finish', $local), ['confirmed' => 1])->assertRedirect();
        $this->postJson(route('stock-input.scan-barcode'), ['barcode' => '20000001'])->assertOk();
        $this->postJson(route('export.receiving.place', $box), $place)
            ->assertJsonValidationErrors('stock_opname')->assertSee($export->code);
        try {
            $service->receive(['box_number' => '10000003', 'receive_token' => (string) Str::uuid()] + $receipt, $this->admin);
            $this->fail('Penerimaan ekspor harus ditolak.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('stock_opname', $error->errors());
        }
        $this->assertDatabaseMissing('export_stock_boxes', ['box_number' => '10000003']);
        $this->assertNull($box->fresh()->current_pallet_id);
        $this->post(route('export.stock-opname.finish', $export), ['confirmed' => 1])->assertRedirect();
        $this->postJson(route('export.receiving.place', $box), $place)->assertRedirect();
        $this->assertSame('stored', $box->fresh()->state);
    }

    public function test_expiry_sync_skips_only_frozen_stock_and_resumes_after_finish(): void
    {
        $local = $this->local('00000001');
        $local->forceFill(['created_at' => now()->subMonths(14), 'expired_status' => 'active'])->save();
        $export = $this->export('10000001');
        $export->forceFill(['first_received_at' => now()->subMonths(14), 'expired_status' => 'active'])->save();
        $session = $this->start();
        $this->artisan('expired-box:sync-statuses')->assertSuccessful();
        $this->assertSame('active', $local->fresh()->expired_status);
        $this->assertSame('expired', $export->fresh()->expired_status);
        $this->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertRedirect();
        $export->update(['first_received_at' => now()]);
        $session = $this->start('export');
        $this->artisan('expired-box:sync-statuses')->assertSuccessful();
        $this->assertSame('expired', $local->fresh()->expired_status);
        $this->assertSame('expired', $export->fresh()->expired_status);
        $this->post(route('export.stock-opname.finish', $session), ['confirmed' => 1])->assertRedirect();
        $this->artisan('expired-box:sync-statuses')->assertSuccessful();
        $this->assertSame('active', $export->fresh()->expired_status);
    }

    public function test_live_movements_arrivals_and_archives_are_reconciled_and_history_is_immutable(): void
    {
        $first = $this->local('00000001');
        $out = $this->local('00000002');
        $missing = $this->local('00000003', ['expired_status' => 'expired']);
        $session = $this->start();
        $this->scan($session, $first->box_number)->assertOk();
        $out->update(['is_withdrawn' => true, 'withdrawn_at' => now()]);
        $this->scan($session, $out->box_number)->assertOk()->assertJsonPath('outcome', 'ng');
        $first->update(['pcs_quantity' => 20]);
        $this->local('00000004');
        $incoming = $this->local('00000005');
        $this->scan($session, $incoming->box_number)->assertOk()->assertJsonPath('outcome', 'ok');
        $this->local('00000006')->delete();
        $this->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $session->refresh();
        foreach (['baseline' => 3, 'present' => 4, 'found' => 2, 'missing' => 2, 'arrivals' => 3, 'departed' => 2, 'ng' => 1] as $key => $value) {
            $this->assertSame($value, $session->summary[$key], $key);
        }
        $this->assertSame('completed', $session->status);
        $this->assertNull($session->active_scope);
        $this->assertSame(80, $session->items()->where('box_number', $first->box_number)->sole()->initial_snapshot['pcs_quantity']);
        $this->assertSame(20, $session->items()->where('box_number', $first->box_number)->sole()->current_snapshot['pcs_quantity']);
        $summary = $session->summary;
        $first->forceDelete();
        $missing->update(['is_withdrawn' => true]);
        $this->local('00000007');
        $this->get(route('stock-opname.show', $session))->assertOk()->assertViewHas('summary', $summary)
            ->assertSee('00000003')->assertSee('00000004')->assertDontSee('00000007');
        $this->scan($session, '00000007')->assertUnprocessable();
        $this->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame($summary, $session->fresh()->summary);
        $this->assertSame(1, AuditLog::where('type', 'stock_opname')->where('action', 'completed')->count());
        $this->get(route('stock-opname.index'))->assertOk()->assertSee($session->code);
        $this->assertNotSame($session->id, $this->start()->id);
    }

    public function test_expired_and_active_qa_boxes_are_included_but_retired_handled_sources_are_not(): void
    {
        $expired = $this->local('00000001', ['expired_status' => 'expired']);
        $qa = $this->local('00000002', ['expired_status' => 'handled']);
        $old = $this->local('00000003', ['expired_status' => 'handled']);
        ExpiredBoxHandling::create(['source_box_id' => $qa->id, 'source_box_number' => $qa->box_number,
            'part_number' => $qa->part_number, 'pcs_quantity' => 80, 'original_stored_at' => now()->subYear(),
            'status' => 'at_qa', 'source_snapshot' => $qa->toArray()]);
        $session = $this->start();
        $this->assertSame(2, $session->items()->count());
        $this->scan($session, $expired->box_number)->assertOk()->assertJsonPath('outcome', 'ok');
        $this->scan($session, $qa->box_number)->assertOk()->assertJsonPath('outcome', 'ok');
        $this->scan($session, $old->box_number)->assertOk()->assertJsonPath('outcome', 'ng');
    }

    public function test_export_received_and_stored_boxes_are_checked_and_shipping_preserves_the_scan_history(): void
    {
        $received = $this->export('00000001');
        $stored = $this->export('00000002');
        $location = \App\Models\ExportMasterLocation::create(['code' => 'OP-EX-A1', 'is_occupied' => true]);
        $pallet = \App\Models\ExportStockPallet::create(['master_location_id' => $location->id,
            'initial_location_id' => $location->id, 'location_code' => $location->code, 'created_by' => $this->admin->id]);
        $stored->update(['state' => 'stored', 'current_pallet_id' => $pallet->id, 'stored_at' => now(), 'stored_by' => $this->admin->id]);
        $session = $this->start('export');
        $this->scan($session, $stored->box_number)->assertOk()->assertJsonPath('outcome', 'ok')
            ->assertJsonPath('snapshot.location', 'OP-EX-A1');
        $this->scan($session, $received->box_number)->assertOk()->assertJsonPath('outcome', 'ok');
        $stored->delete();
        $this->post(route('export.stock-opname.finish', $session), ['confirmed' => 1])->assertSessionHasNoErrors();
        $summary = $session->fresh()->summary;
        $this->assertSame(2, $summary['baseline']);
        $this->assertSame(1, $summary['found']);
        $this->assertSame(1, $summary['departed']);
        $this->assertSame(0, $summary['missing']);
        $this->get(route('export.stock-opname.show', ['opname' => $session, 'tab' => 'scans']))->assertOk()
            ->assertSee('00000002')->assertSee('OP-EX-A1');
        $this->get(route('stock-opname.index'))->assertOk()->assertDontSee($session->code);
    }

    public function test_permissions_allow_operators_to_scan_only_their_scope_and_supervisors_to_read_only(): void
    {
        $local = $this->start();
        $export = $this->start('export');
        foreach (['warehouse_operator' => ['stock-opname', $local, 'export.stock-opname'],
            'export_operator' => ['export.stock-opname', $export, 'stock-opname']] as $role => [$base, $session, $other]) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)->get(route($base.'.index'))->assertOk();
            $this->get(route($other.'.index'))->assertForbidden();
            $this->scan($session, '123')->assertOk()->assertJsonPath('outcome', 'ng');
        }
        $this->actingAs(User::factory()->create(['role' => 'supervisi']));
        foreach (['stock-opname' => $local, 'export.stock-opname' => $export] as $base => $session) {
            $this->get(route($base.'.show', $session))->assertOk()->assertDontSee('data-opname-scan', false);
            $this->post(route($base.'.start'), ['request_token' => (string) Str::uuid()])->assertForbidden();
            $this->post(route($base.'.announce'), ['delay_minutes' => 1, 'request_token' => (string) Str::uuid()])->assertForbidden();
            $this->post(route($base.'.finish', $session), ['confirmed' => 1])->assertForbidden();
            $this->scan($session, '123')->assertForbidden();
        }
    }

    public function test_announced_deadline_locks_only_its_scope_without_creating_an_opname_session(): void
    {
        $this->freezeSecond(function () {
            $this->postJson(route('stock-opname.start'), ['request_token' => (string) Str::uuid()])
                ->assertJsonValidationErrors('announcement_id');
            $token = (string) Str::uuid();
            $data = ['delay_minutes' => 2, 'request_token' => $token];
            $this->post(route('stock-opname.announce'), $data)->assertRedirect(route('stock-opname.index'));
            $this->post(route('stock-opname.announce'), $data)->assertSessionHasNoErrors();
            $this->postJson(route('stock-opname.announce'), ['delay_minutes' => 1, 'request_token' => (string) Str::uuid()])
                ->assertJsonValidationErrors('opname');
            $announcement = StockOpnameAnnouncement::sole();
            $this->assertSame(now()->addMinutes(2)->getTimestampMs(), $announcement->locks_at->getTimestampMs());
            $this->getJson(route('stock-opname-notices'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('announcements.0.announcedByCurrentUser', true);

            $other = User::factory()->create(['role' => 'warehouse_operator']);
            $this->actingAs($other)->getJson(route('stock-opname-notices'))->assertOk()
                ->assertJsonPath('announcements.0.scope', 'domestic')->assertJsonPath('announcements.0.announcedByCurrentUser', false)
                ->assertJsonPath('announcements.0.locksAt', $announcement->locks_at->getTimestampMs());
            $start = ['announcement_id' => $announcement->id, 'request_token' => (string) Str::uuid()];
            $this->postJson(route('stock-opname.start'), $start)->assertJsonValidationErrors('opname');
            $this->travel(119)->seconds();
            $this->assertSame('writable', StockFreeze::localTransaction(fn () => 'writable'));
            $this->travel(1)->seconds();
            $this->assertDatabaseCount('stock_opname_sessions', 0);
            $this->postJson(route('stock-input.scan-barcode'), ['barcode' => '00000003'])->assertJsonValidationErrors('stock_opname');
            $this->assertNull(StockFreeze::active('export'));
            try {
                StockFreeze::localTransaction(fn () => $this->fail('Scheduled lock admitted a stock mutation.'));
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('stock_opname', $error->errors());
            }
            $this->get(route('stock-opname.index'))->assertOk()->assertSee('Stok terkunci')->assertSee('Mulai sesi opname');
            $this->post(route('stock-opname.start'), $start)->assertSessionHasNoErrors();
            $session = StockOpnameSession::sole();
            $this->assertSame($other->id, $session->started_by);
            $this->assertNull($announcement->fresh()->pending_scope);
            $this->assertInstanceOf(StockOpnameSession::class, StockFreeze::active('domestic'));
            $this->actingAs($this->admin)->post(route('stock-opname.finish', $session), ['confirmed' => 1])->assertSessionHasNoErrors();
            $this->assertNull(StockFreeze::active('domestic'));
        });
    }

    public function test_announcement_owner_can_start_early_and_other_authenticated_roles_receive_the_notice(): void
    {
        $this->freezeSecond(function () {
            $this->local('00000001');
            $this->post(route('stock-opname.announce'), ['delay_minutes' => 5, 'request_token' => (string) Str::uuid()])
                ->assertRedirect(route('stock-opname.index'));
            $notice = StockOpnameAnnouncement::sole();
            $start = ['announcement_id' => $notice->id, 'request_token' => (string) Str::uuid()];

            $this->actingAs(User::factory()->create(['role' => 'export_operator']));
            $this->getJson(route('stock-opname-notices'))->assertOk()->assertJsonPath('announcements.0.scope', 'domestic');
            $this->postJson(route('stock-opname.start'), $start)->assertForbidden();
            $this->postJson(route('export.stock-opname.start'), $start)->assertJsonValidationErrors('opname');
            $this->actingAs($this->admin)->get(route('stock-opname.index'))->assertOk()->assertSee('Mulai sekarang');
            $this->assertTrue($notice->locks_at->isFuture());
            $this->post(route('stock-opname.start'), $start)->assertSessionHasNoErrors();
            $session = StockOpnameSession::sole();
            $this->assertSame(['00000001'], $session->items()->pluck('box_number')->all());
            $this->post(route('stock-opname.start'), $start)->assertRedirect(route('stock-opname.show', $session));
            $this->getJson(route('stock-opname-notices'))->assertOk()->assertJsonPath('announcements', [])
                ->assertJsonPath('activeSessions.0.scope', 'domestic')->assertJsonPath('activeSessions.0.id', $notice->id);
        });
    }

    public function test_pausing_releases_local_stock_and_resuming_reconciles_before_accepting_new_scans(): void
    {
        $this->freezeSecond(function () {
            $moved = $this->local('00001001');
            $adjusted = $this->local('00001002');
            $unchanged = $this->local('00001003');
            $departed = $this->local('00001004');
            $pallet = Pallet::create(['pallet_number' => 'PLT-001']);
            $pallet->boxes()->attach($moved->id);
            $source = MasterLocation::create(['code' => 'A-01', 'is_occupied' => true, 'current_pallet_id' => $pallet->id]);
            $target = MasterLocation::create(['code' => 'B-05']);
            StockLocation::create(['pallet_id' => $pallet->id, 'master_location_id' => $source->id,
                'warehouse_location' => $source->code, 'stored_at' => now()]);
            $move = ['pallet_id' => $pallet->id, 'location_id' => $target->id];
            $local = $this->start();
            $export = $this->start('export');
            $savedToken = (string) Str::uuid();
            $this->scan($local, $moved->box_number, $savedToken)->assertJsonPath('outcome', 'ok');
            foreach ([$adjusted, $unchanged, $departed] as $box) {
                $this->scan($local, $box->box_number)->assertJsonPath('outcome', 'ok');
            }

            $pause = ['confirmed' => 1, 'scan_revision' => 0];
            $this->post(route('stock-opname.pause', $local), $pause)->assertRedirect(route('stock-opname.show', $local));
            $this->post(route('stock-opname.pause', $local), $pause)->assertSessionHasNoErrors();
            $this->assertNull(StockFreeze::active('domestic'));
            $this->assertTrue(StockFreeze::active('export')->is($export));
            $this->get(route('stock-opname.index'))->assertSee('Dijeda');
            $this->get(route('stock-opname.show', $local))->assertSee('Lanjutkan Stock Opname')->assertDontSee('data-opname-scan', false);
            $this->getJson(route('stock-opname-notices'))->assertJsonCount(1, 'activeSessions');
            $this->scan($local, $moved->box_number)->assertJsonValidationErrors('opname');
            $this->postJson(route('stock-opname.finish', $local), $pause)->assertJsonValidationErrors('opname');
            $this->postJson(route('stock-opname.announce'), ['delay_minutes' => 1, 'request_token' => (string) Str::uuid()])
                ->assertJsonValidationErrors('opname');
            $this->postJson(route('move-pallet.store'), $move)->assertOk();
            StockFreeze::localTransaction(function () use ($adjusted, $departed) {
                $adjusted->update(['pcs_quantity' => 72]);
                $departed->delete();
                $this->local('00001005');
            });

            $schedule = ['scan_revision' => 0, 'delay_minutes' => 2, 'request_token' => (string) Str::uuid()];
            $this->post(route('stock-opname.resume-schedule', $local), $schedule)->assertSessionHasNoErrors();
            $this->post(route('stock-opname.resume-schedule', $local), $schedule)->assertSessionHasNoErrors();
            $this->get(route('stock-opname.show', $local))->assertSee('Lanjutkan sekarang');
            $this->getJson(route('stock-opname-notices'))->assertJsonPath('announcements.0.resumeSessionId', $local->id);
            $this->travel(119)->seconds();
            $this->assertSame('writable', StockFreeze::localTransaction(fn () => 'writable'));
            $this->travel(1)->seconds();
            $this->postJson(route('move-pallet.store'), $move)->assertJsonValidationErrors('stock_opname');
            $this->getJson(route('stock-opname.show', $local))->assertOk()
                ->assertJsonPath('summary.found', 1)->assertJsonPath('summary.missing', 3)
                ->assertJsonPath('summary.arrivals', 1)->assertJsonPath('summary.departed', 1);

            $this->assertSame(1, $local->fresh()->scan_revision);
            $this->assertSame(4, $local->scans()->count());
            $this->assertSame('B-05', $local->items()->where('box_number', $moved->box_number)->sole()->current_snapshot['location']);
            $this->assertSame(72, $local->items()->where('box_number', $adjusted->box_number)->sole()->current_snapshot['pcs_quantity']);
            $this->scan($local, $moved->box_number)->assertJsonValidationErrors('opname');
            $this->scan($local, $moved->box_number, $savedToken)->assertOk()->assertJsonPath('snapshot.location', 'A-01');
            $this->postJson(route('stock-opname.pause', $local), $pause)->assertJsonValidationErrors('opname');
            $local->refresh();
            $this->scan($local, $unchanged->box_number)->assertJsonPath('outcome', 'duplicate');
            $this->scan($local, $moved->box_number)->assertJsonPath('outcome', 'ok')->assertJsonPath('snapshot.location', 'B-05');
            $this->postJson(route('stock-opname.scan', $local), ['scan_revision' => 1, 'scans' => [
                ['box_number' => $adjusted->box_number, 'request_token' => (string) Str::uuid()],
                ['box_number' => '00001005', 'request_token' => (string) Str::uuid()],
            ]])->assertOk()->assertJsonPath('summary.found', 4);
            $this->assertSame(1, AuditLog::where('type', 'stock_opname')->where('action', 'resumed')->count());
            $this->post(route('stock-opname.finish', $local), ['confirmed' => 1, 'scan_revision' => 1])->assertSessionHasNoErrors();
            $this->assertNull(StockFreeze::active('domestic'));
        });
    }

    public function test_export_resume_now_requires_the_announcer_and_supports_multiple_pauses(): void
    {
        $box = $this->export('00002001');
        $session = $this->start('export');
        $base = 'export.stock-opname';
        $this->scan($session, $box->box_number)->assertOk();
        foreach ([0, 1] as $revision) {
            $pause = ['confirmed' => 1, 'scan_revision' => $revision];
            $schedule = ['scan_revision' => $revision, 'delay_minutes' => 5, 'request_token' => (string) Str::uuid()];
            $supervisor = User::factory()->create(['role' => 'supervisi']);
            $this->actingAs($supervisor)->postJson(route($base.'.pause', $session), $pause)->assertForbidden();
            $this->postJson(route($base.'.resume-schedule', $session), $schedule)->assertForbidden();
            $this->actingAs($this->admin)->post(route($base.'.pause', $session), $pause)->assertSessionHasNoErrors();
            $this->assertNull(StockFreeze::active('export'));
            $this->post(route($base.'.resume-schedule', $session), $schedule)->assertSessionHasNoErrors();
            $notice = $session->pendingResume()->sole();
            $resume = ['announcement_id' => $notice->id];
            $this->actingAs($supervisor)->postJson(route($base.'.resume', $session), $resume)->assertForbidden();
            $this->actingAs(User::factory()->create(['role' => 'export_operator']))
                ->postJson(route($base.'.resume', $session), $resume)->assertJsonValidationErrors('opname');
            $this->actingAs($this->admin)->post(route($base.'.resume', $session), $resume)->assertSessionHasNoErrors();
            $this->post(route($base.'.resume', $session), $resume)->assertSessionHasNoErrors();
            $this->assertNull($notice->fresh()->pending_scope);
            $this->assertTrue(StockFreeze::active('export')->is($session));
            $this->assertSame($revision + 1, $session->fresh()->scan_revision);
            $this->getJson(route('stock-opname-notices'))->assertJsonPath('activeSessions.0.id', $notice->id);
        }
        $this->scan($session->fresh(), $box->box_number)->assertJsonPath('outcome', 'duplicate');
        $this->assertDatabaseCount('stock_opname_sessions', 1);
        $this->assertSame(2, AuditLog::where('type', 'export_stock_opname')->where('action', 'resumed')->count());
    }

    public function test_shared_session_tracks_each_operator_and_rejects_invalid_filters_before_recording(): void
    {
        $this->local('00000001');
        $session = $this->start();
        $this->scan($session, '00000001')->assertOk();
        $actor = User::factory()->create(['role' => 'warehouse_operator']);
        $this->actingAs($actor);
        $this->assertSame($session->id, $this->start()->id);
        $this->scan($session, '00000001')->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->postJson(route('stock-opname.scan', $session), ['box_number' => '00000001',
            'request_token' => (string) Str::uuid(), 'tab' => 'invalid'])->assertUnprocessable();
        $this->assertSame(2, $session->scans()->count());
        $this->assertSame($actor->id, $session->scans()->latest('id')->first()->scanned_by);
        $this->assertSame($this->admin->id, $session->items()->sole()->first_scanned_by);
        $this->post(route('stock-opname.finish', $session))->assertSessionHasErrors('confirmed');
    }

    public function test_failed_completion_audit_rolls_back_results_and_keeps_the_session_active(): void
    {
        $this->local('00000001');
        $session = $this->start();
        $this->local('00000002');
        AuditLog::creating(function ($log) {
            if ($log->type === 'stock_opname' && $log->action === 'completed') throw new \RuntimeException('Audit unavailable');
        });
        try {
            app(StockOpnameService::class)->finish($session->id, $this->admin);
            $this->fail('Expected audit failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('Audit unavailable', $error->getMessage());
        } finally {
            AuditLog::flushEventListeners();
        }
        $this->assertSame('active', $session->fresh()->status);
        $this->assertSame('domestic', $session->fresh()->active_scope);
        $this->postJson(route('stock-input.scan-barcode'), ['barcode' => '00000003'])
            ->assertJsonValidationErrors('stock_opname');
        $this->assertSame(1, $session->items()->count());
    }
}
