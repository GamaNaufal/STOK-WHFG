<?php

namespace Tests\Feature;

use App\Models\{ExportCustomer, ExportDeliveryPlan, ExportFulfillmentBox, ExportMasterLocation, ExportPalletPlan, PartSetting, ExportPlannedPallet, ExportStockBox, ExportStockPallet, MasterLocation, RoleFeatureAccess, User};
use App\Services\{ExportCustomerReservationService, ExportDeliveryPlanService, ExportFulfillmentCompletionService, ExportPalletPlanningService, ExportStockReceivingService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ExportStockFilterExportTest extends TestCase
{
    use RefreshDatabase, \Tests\Concerns\SeedsExistingExportStock;

    private User $operator;
    private PartSetting $part;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->operator = User::factory()->create(['role' => 'export_operator']);
        $this->actingAs($this->operator);
        $this->part = PartSetting::create(['part_number' => '00123-001', 'qty_box' => 100]);
    }

    private function pallet(string $code): ExportStockPallet
    {
        $location = ExportMasterLocation::create(['code' => $code]);
        return ExportStockPallet::create(['master_location_id' => $location->id, 'initial_location_id' => $location->id,
            'location_code' => $code, 'created_by' => $this->operator->id]);
    }

    private function box(string $number, ?ExportStockPallet $pallet = null, array $extra = []): ExportStockBox
    {
        return ExportStockBox::create($extra + ['box_number' => $number, 'part_setting_id' => $this->part->id,
            'part_number' => $this->part->part_number, 'pcs_quantity' => 100, 'state' => $pallet ? 'stored' : 'received',
            'receive_token' => (string) Str::uuid(), 'first_received_at' => now()->subDay(), 'received_by' => $this->operator->id,
            'current_pallet_id' => $pallet?->id, 'stored_at' => $pallet ? now() : null,
            'stored_by' => $pallet ? $this->operator->id : null]);
    }

    private function plannedPallet(string $code, int $position = 1): ExportStockPallet
    {
        $pallet = $this->pallet($code);
        $delivery = app(ExportDeliveryPlanService::class)->save(['plan_code' => 'RD-'.$code, 'customer_name' => 'Customer',
            'delivery_deadline' => '2026-11-10', 'source_type' => 'manual',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => 100]]], $this->operator);
        $plan = ExportPalletPlan::create(['export_delivery_plan_id' => $delivery->id, 'delivery_revision' => 1,
            'created_by' => $this->operator->id, 'updated_by' => $this->operator->id]);
        $planned = ExportPlannedPallet::create(['export_pallet_plan_id' => $plan->id, 'position' => $position,
            'master_location_id' => $pallet->master_location_id, 'location_code' => $code]);
        $pallet->update(['export_planned_pallet_id' => $planned->id]);
        return $pallet;
    }

    private function workbook(array $filters = [])
    {
        $response = $this->get(route('export.stock.export', $filters))->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $path = $response->baseResponse->getFile()->getPathname();
        Cell::setValueBinder(new DefaultValueBinder());
        $workbook = IOFactory::load($path);
        $this->beforeApplicationDestroyed(fn () => $workbook->disconnectWorksheets());
        unlink($path);
        return $workbook;
    }

    private function customer(string $code, string $name): ExportCustomer
    {
        return ExportCustomer::create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }

    private function own(ExportStockBox $box, ExportCustomer $customer): ExportStockBox
    {
        app(ExportCustomerReservationService::class)->attach($box, $customer->id, $this->operator, 'Reservasi fixture.');
        return $box;
    }

    private function commit(ExportStockBox $box, ?ExportCustomer $customer, string $code): ExportDeliveryPlan
    {
        $pallet = $this->plannedPallet($code)->plannedPallet;
        $delivery = $pallet->palletPlan->deliveryPlan;
        if ($customer) {
            $delivery->customerLink()->create(['export_customer_id' => $customer->id, 'source_name' => 'Nama historis']);
        }
        $item = $pallet->items()->create(['part_setting_id' => $box->part_setting_id, 'part_number' => $box->part_number,
            'pcs_per_box' => $box->pcs_quantity, 'box_quantity' => 1]);
        ExportFulfillmentBox::create(['export_stock_box_id' => $box->id, 'box_number' => $box->box_number,
            'export_planned_pallet_item_id' => $item->id, 'part_setting_id' => $box->part_setting_id, 'pcs_quantity' => $box->pcs_quantity,
            'first_received_at' => $box->first_received_at, 'reserved_at' => now(), 'reserved_by' => $this->operator->id]);

        return $delivery;
    }

    public function test_physical_filters_combine_with_search_and_status_and_remain_in_pagination(): void
    {
        $first = $this->pallet('EX-A1'); $second = $this->pallet('EX-A2');
        for ($i = 1; $i <= 21; $i++) $this->box(str_pad((string) $i, 8, '0', STR_PAD_LEFT), $first);
        $this->box('00000100', $second); $this->box('00000101');
        $filters = ['location_id' => $first->master_location_id, 'status' => 'spare', 'q' => '00123-001', 'part_number' => '00123-001'];
        $response = $this->get(route('export.stock.index', $filters))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->total() === 21 && $boxes->count() === 20)
            ->assertSee('Export Excel')->assertSee('id="stock-mode"', false)->assertSee('id="stock-location"', false)
            ->assertDontSee('id="stock-pallet"', false)->assertDontSee('Cari stok</button>', false);
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(2, $xpath->query('//form[@id="export-stock-filters"]//input[@type="search"]')->length);
        $this->assertSame(2, $xpath->query('//fieldset[@id="stock-mode"]//input[@type="radio"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="q" and contains(@placeholder, "nomor part")]')->length);
        $this->assertStringContainsString('location_id='.$first->master_location_id, $response->viewData('boxes')->nextPageUrl());
        $this->assertStringContainsString('part_number=00123', $response->viewData('boxes')->nextPageUrl());
        $this->get(route('export.stock.index', $filters + ['stock_page' => 2]))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->count() === 1);
        $this->get(route('export.stock.index', ['location_id' => $second->master_location_id]))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->pluck('box_number')->all() === ['00000100']);
        $this->get(route('export.stock.index', ['q' => 'EX-A1', 'location_id' => $second->master_location_id]))->assertOk()
            ->assertSee('Tidak ada box yang cocok')->assertViewHas('boxes', fn ($boxes) => $boxes->total() === 0);

        $sheet = $this->workbook($filters + ['stock_page' => 2])->getActiveSheet();
        $this->assertSame(22, $sheet->getHighestRow());
        $this->assertSame('00000001', (string) $sheet->getCell('A2')->getValue());
        $this->assertSame('00000021', (string) $sheet->getCell('A22')->getValue());
        $this->assertSame('EX-A1', (string) $sheet->getCell('F22')->getValue());
        $this->assertSame('Stok cadangan', (string) $sheet->getCell('G2')->getValue());
    }

    public function test_reservation_does_not_move_box_into_destination_filter_or_hide_source(): void
    {
        $source = $this->pallet('SOURCE'); $box = $this->box('00000001', $source);
        $source->location->update(['is_occupied' => true]);
        $target = ExportMasterLocation::create(['code' => 'TARGET']);
        $delivery = app(ExportDeliveryPlanService::class)->save(['plan_code' => 'RD-FILTER', 'customer_name' => 'Customer',
            'delivery_deadline' => '2026-11-10', 'source_type' => 'manual',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => 100]]], $this->operator);
        app(ExportPalletPlanningService::class)->save($delivery->id, ['revision' => 0, 'delivery_revision' => 1, 'action' => 'finalize',
            'pallets' => [['master_location_id' => $target->id, 'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => 1]]]]], $this->operator);

        $response = $this->get(route('export.stock.index', ['location_id' => $source->master_location_id, 'status' => 'reserved']))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->total() === 1)
            ->assertViewHas('filterLocations', fn ($locations) => $locations->pluck('id')->all() === [$source->master_location_id]);
        $response->assertSee('Direservasi · menunggu penempatan')->assertSee('RD-FILTER');
        $this->assertTrue($box->fresh()->fulfillment->allocationNotice->automatic_preparation);
        $html = $this->getJson(route('export.stock.index', ['mode' => 'pallet', 'status' => 'spare',
            'location_id' => $source->master_location_id]))->assertOk()->assertJsonPath('count', 1)->json('html');
        foreach (['Stok cadangan', 'Memiliki reservasi', 'RD-FILTER', 'Pallet 1', 'TARGET', 'SOURCE'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->get(route('export.stock.index', ['location_id' => $target->id]))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->total() === 0);
        $sheet = $this->workbook(['location_id' => $source->master_location_id, 'status' => 'reserved'])->getActiveSheet();
        $this->assertSame('Pallet cadangan', (string) $sheet->getCell('E2')->getValue());
        $this->assertSame('SOURCE', (string) $sheet->getCell('F2')->getValue());
        $this->assertSame('RD-FILTER', (string) $sheet->getCell('H2')->getValue());
        $this->assertSame('Pallet 1', (string) $sheet->getCell('I2')->getValue());
        $this->assertSame('TARGET', (string) $sheet->getCell('J2')->getValue());
        $this->assertSame('Stok cadangan', (string) $sheet->getCell('G2')->getValue());
        $this->assertSame($source->id, $box->fresh()->current_pallet_id);
        $this->assertNull($box->fresh()->fulfillment->placed_at);
    }

    public function test_export_keeps_ids_and_user_text_literal_and_has_numeric_pcs_and_dates(): void
    {
        $this->box('00000123', extra: ['part_number' => '=1+1']);
        $sheet = $this->workbook(['status' => 'pending', 'q' => '00000123'])->getActiveSheet();
        $this->assertSame('00000123', (string) $sheet->getCell('A2')->getValue());
        $this->assertSame(DataType::TYPE_INLINE, $sheet->getCell('A2')->getDataType());
        $this->assertSame('=1+1', (string) $sheet->getCell('B2')->getValue());
        $this->assertSame(DataType::TYPE_INLINE, $sheet->getCell('B2')->getDataType());
        $this->assertSame(100, $sheet->getCell('C2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('D2')->getDataType());
        $this->assertSame('Menunggu penempatan', (string) $sheet->getCell('E2')->getValue());
        $this->assertSame('Stok cadangan', (string) $sheet->getCell('G2')->getValue());
        $this->assertSame('A2', $sheet->getFreezePane());
        $this->assertSame('A1:K2', $sheet->getAutoFilter()->getRange());
        $this->assertSame('Customer pemilik', (string) $sheet->getCell('K1')->getValue());
        $this->assertSame('Umum', (string) $sheet->getCell('K2')->getValue());
    }

    public function test_empty_stock_and_empty_export_keep_filters_and_readable_headers(): void
    {
        $this->get(route('export.stock.index'))->assertOk()->assertSee('Belum ada stok ekspor')
            ->assertViewHas('filterLocations', fn ($locations) => $locations->isEmpty());
        $empty = $this->pallet('EMPTY');
        $this->get(route('export.stock.index'))->assertViewHas('filterLocations', fn ($locations) => $locations->isEmpty());
        $sheet = $this->workbook(['location_id' => $empty->master_location_id])->getActiveSheet();
        $this->assertSame(1, $sheet->getHighestRow());
        $this->assertSame('ID Box', (string) $sheet->getCell('A1')->getValue());
        $this->assertSame('Lokasi tujuan', (string) $sheet->getCell('J1')->getValue());
    }

    public function test_filters_reject_domestic_locations_and_invalid_values_on_both_endpoints(): void
    {
        $domestic = MasterLocation::create(['code' => 'LOCAL']);
        foreach (['export.stock.index', 'export.stock.export'] as $route) {
            foreach ([['location_id' => $domestic->id], ['mode' => 'invalid'], ['status' => 'invalid'], ['location_id' => 'bad']] as $filters) {
                $this->getJson(route($route, $filters))->assertUnprocessable()->assertJsonValidationErrors(array_key_first($filters));
            }
        }
    }

    public function test_excel_endpoint_uses_existing_export_stock_permission(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'warehouse_operator']))->get(route('export.stock.export'))->assertForbidden();
        $this->actingAs($this->operator);
        RoleFeatureAccess::create(['role' => 'export_operator', 'permissions' => []]);
        $this->get(route('export.stock.export'))->assertForbidden();
    }

    public function test_pallet_view_groups_all_matching_boxes_and_loads_contents_with_separate_pagination(): void
    {
        $first = $this->pallet('A1'); $second = $this->pallet('A2');
        for ($i = 1; $i <= 21; $i++) $this->box(str_pad((string) $i, 8, '0', STR_PAD_LEFT), $first);
        $this->box('00000022', $second); $this->box('00000023');
        $groups = $this->getJson(route('export.stock.index', ['mode' => 'pallet']))->assertOk()
            ->assertJsonPath('count', 23)->json('html');
        $this->assertStringContainsString('21 box', $groups);
        $this->assertStringContainsString('2.100 PCS', $groups);
        $this->assertStringContainsString('Lihat detail Pallet cadangan di lokasi A1', $groups);
        $this->assertStringNotContainsString('<details', $groups);
        $this->assertSame(3, substr_count($groups, 'data-export-stock-pallet='));
        $this->assertStringContainsString('Belum ditempatkan', $groups);
        $this->assertStringNotContainsString('00000001', $groups);
        $this->assertStringNotContainsString('<html', $groups);
        $page = $this->getJson(route('export.stock.pallet-boxes', ['pallet' => $first->id, 'mode' => 'pallet']))->assertOk()->json('html');
        $this->assertStringContainsString('stock-pallet-detail-heading', $page);
        $this->assertStringContainsString('Lokasi A1', $page);
        $this->assertStringContainsString('21 box sesuai filter', $page);
        $this->assertStringContainsString('00000001', $page);
        $this->assertStringNotContainsString('00000021', $page);
        $this->assertStringNotContainsString('00000022', $page);
        $this->assertStringContainsString('box_page=2', $page);
        $last = $this->getJson(route('export.stock.pallet-boxes', ['pallet' => $first->id, 'box_page' => 2]))->assertOk()->json('html');
        $this->assertStringContainsString('00000021', $last);
        $this->assertStringNotContainsString('00000022', $last);
        $unplaced = $this->getJson(route('export.stock.pallet-boxes', ['pallet' => 'unplaced']))->assertOk()->json('html');
        $this->assertStringContainsString('00000023', $unplaced);
        $this->assertStringNotContainsString('00000022', $unplaced);
        $this->get(route('export.stock.pallet-boxes', ['pallet' => $first->id]))->assertOk()->assertSee('Isi Pallet Ekspor');
    }

    public function test_search_finds_exact_pallet_position_delivery_code_and_physical_location_in_both_modes(): void
    {
        $first = $this->plannedPallet('A1'); $second = $this->plannedPallet('A2'); $ten = $this->plannedPallet('A10', 10);
        $this->box('00000001', $first); $this->box('00000002', $second); $this->box('00000003', $ten);
        foreach (['box', 'pallet'] as $mode) {
            $this->getJson(route('export.stock.index', ['q' => 'Pallet 1', 'mode' => $mode]))->assertOk()->assertJsonPath('count', 2);
            $this->getJson(route('export.stock.index', ['q' => 'Pallet 10', 'mode' => $mode]))->assertOk()->assertJsonPath('count', 1);
            $this->getJson(route('export.stock.index', ['q' => 'RD-A2', 'mode' => $mode]))->assertOk()->assertJsonPath('count', 1);
            $this->getJson(route('export.stock.index', ['q' => 'A2', 'mode' => $mode]))->assertOk()->assertJsonPath('count', 1);
        }
        $html = $this->getJson(route('export.stock.index', ['q' => 'Pallet 1', 'mode' => 'pallet']))->json('html');
        $this->assertStringContainsString('RD-A1', $html);
        $this->assertStringContainsString('RD-A2', $html);
        $this->assertStringNotContainsString('RD-A10', $html);
        $sheet = $this->workbook(['q' => 'Pallet 1', 'mode' => 'pallet'])->getActiveSheet();
        $this->assertSame(3, $sheet->getHighestRow());
        $this->assertSame('Pallet 1', (string) $sheet->getCell('E2')->getValue());
        $this->assertSame('00000002', (string) $sheet->getCell('A3')->getValue());
    }

    public function test_group_contents_keep_filters_and_never_include_another_pallets_boxes(): void
    {
        $first = $this->pallet('A1'); $second = $this->pallet('A2');
        $this->box('00000001', $first); $this->box('00000002', $first, ['part_number' => 'OTHER']);
        $this->box('00000003', $second);
        $filters = ['mode' => 'pallet', 'q' => 'A1', 'part_number' => '00123-001', 'status' => 'spare', 'location_id' => $first->master_location_id];
        $groups = $this->getJson(route('export.stock.index', $filters))->assertOk()->assertJsonPath('count', 1)->json('html');
        $this->assertStringContainsString('dari 2 box fisik di pallet', $groups);
        $html = $this->getJson(route('export.stock.pallet-boxes', ['pallet' => $first->id] + $filters))->assertOk()->json('html');
        $this->assertStringContainsString('00000001', $html);
        $this->assertStringNotContainsString('00000002', $html);
        $this->assertStringNotContainsString('00000003', $html);
        $this->get(route('export.stock.index', $filters))->assertOk()->assertSee('id="stock-part-number"', false)
            ->assertViewHas('filters', fn ($values) => $values['part_number'] === '00123-001');
        $sheet = $this->workbook($filters)->getActiveSheet();
        $this->assertSame(2, $sheet->getHighestRow());
        $this->assertSame('00000001', (string) $sheet->getCell('A2')->getValue());
        $this->getJson(route('export.stock.index', ['mode' => 'pallet', 'q' => 'none']))->assertOk()->assertJsonPath('count', 0);
        foreach (['box', 'pallet'] as $mode) {
            $this->getJson(route('export.stock.index', ['mode' => $mode, 'q' => '00123']))->assertOk()->assertJsonPath('count', 2);
        }
    }

    public function test_only_confirmed_ready_pallets_are_stored_and_reopening_returns_boxes_to_spare(): void
    {
        $location = ExportMasterLocation::create(['code' => 'READY-TARGET']);
        $customer = $this->customer('C-READY', 'Customer Ready');
        $delivery = app(ExportDeliveryPlanService::class)->save(['plan_code' => 'RD-READY-CATEGORY', 'customer_name' => 'Customer Ready',
            'customer_id' => $customer->id,
            'delivery_deadline' => '2026-11-10', 'source_type' => 'manual',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => 100]]], $this->operator);
        $plan = app(ExportPalletPlanningService::class)->save($delivery->id, ['revision' => 0, 'delivery_revision' => 1, 'action' => 'finalize',
            'pallets' => [['master_location_id' => $location->id, 'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => 1]]]]], $this->operator);
        $pallet = $plan->pallets()->sole();
        $box = app(ExportStockReceivingService::class)->receive(['box_number' => '00000001',
            'part_number' => $this->part->part_number, 'receive_token' => (string) Str::uuid(), 'customer_id' => $customer->id], $this->operator);
        $box = $this->seedLegacyExportCommitment($box, $this->operator);
        $this->box('00000002');
        $this->box('00000003', $this->pallet('SPARE-SOURCE'));
        $customerUrl = route('export.stock.index', ['customer' => 'customer:'.$customer->id]);
        $this->get($customerUrl)->assertOk()->assertViewHas('deliveries',
            fn ($rows) => $rows->sole()['reserved'] === 1 && $rows->sole()['ready'] === 0);
        $this->get(route('export.stock.index', ['status' => 'spare']))->assertOk()
            ->assertViewHas('storedCount', 0)->assertViewHas('spareCount', 3)->assertViewHas('resultCount', 3)
            ->assertSee('Memiliki reservasi')->assertSee('RD-READY-CATEGORY')->assertSee('READY-TARGET');
        app(ExportStockReceivingService::class)->place($box->id, ['revision' => $box->fresh()->revision,
            'request_token' => (string) Str::uuid()], $this->operator);
        $this->get($customerUrl)->assertOk()->assertViewHas('deliveries',
            fn ($rows) => $rows->sole()['placed'] === 1 && $rows->sole()['ready'] === 0);
        $this->get(route('export.stock.index', ['status' => 'stored']))->assertOk()->assertViewHas('resultCount', 0);
        $this->get(route('export.stock.index', ['status' => 'spare']))->assertOk()->assertViewHas('resultCount', 3)
            ->assertSee('Menunggu konfirmasi pallet siap');
        $modal = $this->getJson(route('export.stock.show', $box))->assertOk()->json('html');
        $this->assertStringContainsString('Stok cadangan', $modal);
        $this->assertStringContainsString('RD-READY-CATEGORY', $modal);
        $completion = app(ExportFulfillmentCompletionService::class);
        $completion->ready($delivery->id, $pallet->id, ['revision' => $plan->revision, 'fulfillment_revision' => $pallet->fulfillment_revision,
            'request_token' => (string) Str::uuid(), 'location_id' => $location->id], $this->operator);
        $this->get($customerUrl)->assertOk()->assertViewHas('deliveries',
            fn ($rows) => $rows->sole()['ready'] === 1 && $rows->sole()['placed'] === 0);
        $this->get(route('export.stock.index', ['status' => 'stored']))->assertOk()
            ->assertViewHas('storedCount', 1)->assertViewHas('spareCount', 2)
            ->assertViewHas('boxes', fn ($boxes) => $boxes->pluck('id')->all() === [$box->id]);
        $this->get(route('export.stock.index', ['status' => 'spare']))->assertOk()->assertViewHas('resultCount', 2);
        $html = $this->getJson(route('export.stock.index', ['mode' => 'pallet', 'status' => 'stored']))->assertOk()->assertJsonPath('count', 1)->json('html');
        $this->assertStringContainsString('Tersimpan', $html);
        $this->assertStringContainsString('RD-READY-CATEGORY', $html);
        $sheet = $this->workbook(['status' => 'stored'])->getActiveSheet();
        $this->assertSame(2, $sheet->getHighestRow());
        $this->assertSame('Tersimpan', (string) $sheet->getCell('G2')->getValue());
        $this->assertSame('RD-READY-CATEGORY', (string) $sheet->getCell('H2')->getValue());
        $completion->reopen($delivery->id, $pallet->id, ['revision' => $plan->revision,
            'fulfillment_revision' => $pallet->fresh()->fulfillment_revision, 'request_token' => (string) Str::uuid()], $this->operator);
        $this->get($customerUrl)->assertOk()->assertViewHas('deliveries',
            fn ($rows) => $rows->sole()['placed'] === 1 && $rows->sole()['ready'] === 0);
        $this->get(route('export.stock.index', ['status' => 'stored']))->assertOk()->assertViewHas('resultCount', 0);
        $this->get(route('export.stock.index', ['status' => 'spare']))->assertOk()->assertViewHas('resultCount', 3);
    }

    public function test_customer_gap_uses_own_free_stock_once_and_matches_exact_box_capacity(): void
    {
        $alpha = $this->customer('C-A', 'Customer A'); $beta = $this->customer('C-B', 'Customer B');
        $save = fn ($code, $customer, $pcs, $deadline) => app(ExportDeliveryPlanService::class)->save([
            'plan_code' => $code, 'customer_name' => $customer->name, 'customer_id' => $customer->id, 'delivery_deadline' => $deadline, 'source_type' => 'manual',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => $pcs]],
        ], $this->operator);

        $save('RD-A2', $alpha, 220, '2026-11-11');
        $save('RD-A1', $alpha, 120, '2026-11-10');
        $save('RD-CANCELLED', $alpha, 100, '2026-11-09')->update(['status' => 'cancelled']);
        $other = $save('RD-B', $beta, 100, '2026-11-08');
        $source = $this->pallet('FREE-SOURCE');
        $this->box('00000001', $source);
        $target = ExportMasterLocation::create(['code' => 'OTHER-TARGET']);
        app(ExportPalletPlanningService::class)->save($other->id, [
            'revision' => 0, 'delivery_revision' => 1, 'action' => 'finalize',
            'pallets' => [['master_location_id' => $target->id, 'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => 1]]]],
        ], $this->operator);
        $this->own($this->box('00000002', $source), $alpha);
        $this->own($this->box('00000003', $source), $alpha);
        $this->own($this->box('00000004', $source, ['pcs_quantity' => 20, 'is_not_full' => true]), $alpha);
        $this->own($this->box('00000005', $source, ['first_received_at' => now()->subMonths(13)]), $alpha);
        $this->own($this->box('00000006'), $alpha);
        $this->box('00000007', $source);

        $params = ['customer' => 'customer:'.$alpha->id];
        $this->get(route('export.stock.index', $params))->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->count() === 2)
            ->assertViewHas('deliveries', fn ($rows) => $rows->pluck('delivery.plan_code')->all() === ['RD-A1', 'RD-A2'])
            ->assertViewHas('shortages', fn ($rows) => $rows->map(fn ($row) => [
                $row['pcs_per_box'], $row['unallocated'], $row['available'], $row['remaining'],
            ])->all() === [[100, 3, 2, 1], [20, 2, 1, 1]])
            ->assertSee('20 PCS/box · Not Full');
        $response = $this->getJson(route('export.stock.index', $params + [
            'status' => 'free', 'part_number' => $this->part->part_number, 'pcs_per_box' => 20,
        ]))->assertOk()->assertJsonPath('count', 1)->assertJsonPath('stockCounts.free', 1)
            ->assertJsonPath('stockCounts.in_progress', 0);
        $this->assertStringContainsString('00000004', $response->json('html'));
        $this->assertStringNotContainsString('RD-B', $response->json('readiness'));
    }

    public function test_customer_choices_are_only_master_records_including_customers_without_delivery_and_inactive_owners(): void
    {
        $alpha = $this->customer('C-A', 'Customer Alpha');
        $inactive = $this->customer('C-I', 'Customer Inactive');
        $source = $this->pallet('MASTER-SOURCE');
        $this->own($this->box('00000001', $source), $alpha);
        $this->own($this->box('00000002', $source), $inactive);
        $inactive->update(['is_active' => false]);
        $this->box('00000003', $source);
        $this->plannedPallet('LEGACY-NAME');

        $this->get(route('export.stock.index'))->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->all() === [
                'customer:'.$alpha->id => 'C-A · Customer Alpha', 'customer:'.$inactive->id => 'C-I · Customer Inactive (Nonaktif)',
            ])->assertViewHas('resultCount', 3)->assertSee('Semua customer');
        foreach ([$alpha, $inactive] as $customer) {
            $this->get(route('export.stock.index', ['customer' => 'customer:'.$customer->id]))->assertOk()
                ->assertViewHas('resultCount', 1)->assertViewHas('deliveries', fn ($rows) => $rows->isEmpty())
                ->assertViewHas('stockCounts', fn ($counts) => $counts['total'] === 1 && $counts['without_delivery'] === 1 && $counts['total_pcs'] === 100)
                ->assertSee('Tidak ada rencana delivery aktif untuk customer ini. Reservasi stok customer tetap ditampilkan pada daftar.');
        }
    }

    public function test_customer_filter_unites_owner_and_delivery_without_duplicates_and_scopes_pallet_contents_and_excel(): void
    {
        $alpha = $this->customer('C-A', 'Customer Alpha'); $beta = $this->customer('C-B', 'Customer Beta');
        $source = $this->pallet('MIXED-SOURCE');
        $own = $this->own($this->box('00000001', $source), $alpha);
        $both = $this->own($this->box('00000002', $source), $alpha);
        $commonDelivery = $this->box('00000003', $source);
        $this->own($this->box('00000004', $source), $beta);
        $this->box('00000005', $source);
        $this->commit($both, $alpha, 'ALPHA-OWN');
        // Simulate a legacy commitment created before the delivery was linked to a master customer.
        $legacyDelivery = $this->commit($commonDelivery, null, 'ALPHA-GENERAL');
        $legacyDelivery->customerLink()->create(['export_customer_id' => $alpha->id, 'source_name' => 'Nama historis']);
        $this->own($this->box('00000006', $source, ['state' => 'removed']), $alpha);
        $this->own($this->box('00000007', $source), $alpha)->delete();
        $alpha->update(['name' => 'Customer Alpha Baru']);
        $snapshot = ExportStockBox::withTrashed()->get()->toArray();
        $filters = ['customer' => 'customer:'.$alpha->id];

        $this->get(route('export.stock.index', $filters))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->pluck('id')->all() === [$own->id, $both->id, $commonDelivery->id])
            ->assertViewHas('stockCounts', fn ($counts) => $counts['total'] === 3 && $counts['with_delivery'] === 2
                && $counts['without_delivery'] === 1 && $counts['total_pcs'] === 300 && $counts['with_delivery_pcs'] === 200)
            ->assertSee('Customer pemilik · Customer Alpha Baru')->assertSee('Customer pemilik · Umum')->assertSee('Tanpa delivery');
        $groups = $this->getJson(route('export.stock.index', $filters + ['mode' => 'pallet']))->assertOk()
            ->assertJsonPath('count', 3)->json('html');
        $this->assertStringContainsString('3 box', $groups);
        $this->assertStringContainsString('300 PCS', $groups);
        $this->assertStringContainsString('customer%3A'.$alpha->id, $groups);
        $contents = $this->getJson(route('export.stock.pallet-boxes', ['pallet' => $source->id] + $filters))->assertOk()->json('html');
        foreach (['00000001', '00000002', '00000003'] as $number) $this->assertStringContainsString($number, $contents);
        foreach (['00000004', '00000005', '00000006', '00000007'] as $number) $this->assertStringNotContainsString($number, $contents);
        $this->getJson(route('export.stock.index', $filters + ['delivery_status' => 'with_delivery']))->assertOk()->assertJsonPath('count', 2);
        $this->getJson(route('export.stock.index', $filters + ['delivery_status' => 'without_delivery']))->assertOk()->assertJsonPath('count', 1);
        $sheet = $this->workbook($filters + ['delivery_status' => 'with_delivery', 'mode' => 'pallet'])->getActiveSheet();
        $this->assertSame(3, $sheet->getHighestRow());
        $this->assertSame('00000002', (string) $sheet->getCell('A2')->getValue());
        $this->assertSame('00000003', (string) $sheet->getCell('A3')->getValue());
        $this->assertSame('Umum', (string) $sheet->getCell('K3')->getValue());
        $this->getJson(route('export.stock.index'))->assertOk()->assertJsonPath('count', 5);
        $this->assertEquals($snapshot, ExportStockBox::withTrashed()->get()->toArray());
    }

    public function test_typed_part_filter_preserves_customer_scope_and_pagination(): void
    {
        $alpha = $this->customer('C-A', 'Customer Alpha'); $beta = $this->customer('C-B', 'Customer Beta');
        $source = $this->pallet('PART-SOURCE');
        for ($i = 1; $i <= 21; $i++) $this->own($this->box(str_pad((string) $i, 8, '0', STR_PAD_LEFT), $source), $alpha);
        $this->own($this->box('00000101', $source, ['part_number' => $this->part->part_number.'-EXTRA']), $alpha);
        $this->own($this->box('00000102', $source, ['part_number' => 'BETA-ONLY']), $beta);
        $filters = ['customer' => 'customer:'.$alpha->id, 'part_number' => '123', 'delivery_status' => 'without_delivery'];
        $this->get(route('export.stock.index', $filters))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->total() === 22 && str_contains($boxes->nextPageUrl(), 'customer%3A'.$alpha->id))
            ->assertSee('id="stock-part-number" name="part_number" type="search"', false)
            ->assertDontSee('<select class="form-select" id="stock-part-number"', false);
        $this->getJson(route('export.stock.index', $filters + ['stock_page' => 2]))->assertOk()
            ->assertJsonPath('count', 22)->assertJsonPath('stockCounts.total', 22)->assertJsonPath('stockCounts.total_pcs', 2200);
        $this->getJson(route('export.stock.index', ['customer' => 'customer:'.$beta->id, 'part_number' => $this->part->part_number]))->assertOk()
            ->assertJsonPath('count', 0);
        $sheet = $this->workbook($filters + ['stock_page' => 2])->getActiveSheet();
        $this->assertSame(23, $sheet->getHighestRow());
        $this->getJson(route('export.stock.index'))->assertOk()->assertJsonPath('count', 23);
    }

    public function test_typed_part_matches_one_or_more_characters_anywhere_and_keeps_customer_scope(): void
    {
        $alpha = $this->customer('C-A', 'Customer Alpha'); $beta = $this->customer('C-B', 'Customer Beta');
        $source = $this->pallet('PART-PARTIAL');
        foreach (['P7105-001', 'XP71-SUFFIX', 'ABC', 'P_100', 'P%200', 'P!300'] as $index => $number) {
            $this->own($this->box('0000000'.($index + 1), $source, ['part_number' => $number]), $alpha);
        }
        $this->own($this->box('00000007', $source, ['part_number' => 'P7105-BETA']), $beta);
        $this->box('00000008', $source, ['part_number' => 'P7105-GENERAL']);
        $filters = ['customer' => 'customer:'.$alpha->id];
        foreach (['P' => 5, 'p71' => 2, '105' => 1, 'suffix' => 1, 'P_' => 1, 'P%' => 1, 'P!' => 1, 'missing' => 0] as $text => $count) {
            $this->getJson(route('export.stock.index', $filters + ['part_number' => (string) $text]))->assertOk()
                ->assertJsonPath('count', $count)->assertJsonPath('stockCounts.total', $count);
        }
        $this->getJson(route('export.stock.index', $filters + ['part_number' => 'p71', 'mode' => 'pallet']))->assertOk()->assertJsonPath('count', 2);
        $contents = $this->getJson(route('export.stock.pallet-boxes', ['pallet' => $source->id, 'part_number' => 'p71'] + $filters))->assertOk()->json('html');
        $this->assertStringContainsString('00000001', $contents);
        $this->assertStringContainsString('00000002', $contents);
        $this->assertStringNotContainsString('00000007', $contents);
        $this->assertStringNotContainsString('00000008', $contents);
        $sheet = $this->workbook($filters + ['part_number' => 'p71'])->getActiveSheet();
        $this->assertSame(3, $sheet->getHighestRow());
        // Links from readiness must still show exactly one part and capacity.
        $this->getJson(route('export.stock.index', $filters + ['part_number' => 'P7105-001', 'pcs_per_box' => 100]))->assertOk()->assertJsonPath('count', 1);
        $this->getJson(route('export.stock.index', $filters + ['part_number' => 'P71', 'pcs_per_box' => 100]))->assertOk()->assertJsonPath('count', 0);
    }

    public function test_customer_and_delivery_filters_are_validated_for_list_contents_and_excel(): void
    {
        foreach (['export.stock.index', 'export.stock.export', 'export.stock.pallet-boxes'] as $route) {
            foreach ([['customer' => 'Customer legacy'], ['customer' => 'customer:999999'], ['customer' => ['bad']], ['delivery_status' => 'bad']] as $filters) {
                $this->getJson(route($route, ($route === 'export.stock.pallet-boxes' ? ['pallet' => 'unplaced'] : []) + $filters))
                    ->assertUnprocessable()->assertJsonValidationErrors(array_key_first($filters));
            }
        }
    }

    public function test_ajax_list_does_not_load_layout_location_choices_or_destination_catalogs(): void
    {
        $pallet = $this->pallet('A1'); $this->box('00000001', $pallet);
        foreach (['box', 'pallet'] as $mode) {
            DB::enableQueryLog(); DB::flushQueryLog();
            $json = $this->getJson(route('export.stock.index', ['mode' => $mode]))->assertOk()->assertJsonPath('count', 1);
            $queries = DB::getQueryLog(); DB::disableQueryLog();
            $this->assertStringNotContainsString('export-stock-filters', $json->json('html'));
            foreach ($queries as $query) $this->assertStringNotContainsString('master_locations', $query['query']);
        }
    }

    public function test_group_detail_and_ajax_list_use_the_existing_permission_and_reject_missing_pallets(): void
    {
        $this->getJson(route('export.stock.pallet-boxes', ['pallet' => 99999]))->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'warehouse_operator']));
        $this->getJson(route('export.stock.index'))->assertForbidden();
        $this->getJson(route('export.stock.pallet-boxes', ['pallet' => 'unplaced']))->assertForbidden();
        $this->actingAs($this->operator);
        RoleFeatureAccess::create(['role' => 'export_operator', 'permissions' => []]);
        $this->getJson(route('export.stock.pallet-boxes', ['pallet' => 'unplaced']))->assertForbidden();
    }

    public function test_pallet_pagination_counts_groups_without_splitting_a_pallet_between_pages(): void
    {
        for ($i = 1; $i <= 11; $i++) $this->box(str_pad((string) $i, 8, '0', STR_PAD_LEFT), $this->pallet('A'.$i));
        $this->box('00000012');
        $this->get(route('export.stock.index', ['mode' => 'pallet']))->assertOk()->assertViewHas('resultCount', 12)
            ->assertViewHas('palletGroups', fn ($groups) => $groups->total() === 12 && $groups->count() === 10);
        $last = $this->getJson(route('export.stock.index', ['mode' => 'pallet', 'stock_page' => 2]))->assertOk()
            ->assertHeader('Vary', 'Accept')->assertJsonPath('count', 12)->json('html');
        $this->assertStringContainsString('Lihat detail Pallet cadangan di lokasi A11', $last);
        $this->assertStringContainsString('Belum ditempatkan', $last);
        $this->assertStringNotContainsString('Lihat detail Pallet cadangan di lokasi A10', $last);
    }

    public function test_stock_box_headers_sort_filtered_rows_before_paginating(): void
    {
        for ($i = 1; $i <= 22; $i++) {
            $this->box(sprintf('%08d', $i), extra: ['pcs_quantity' => $i * 3]);
        }
        $params = ['q' => $this->part->part_number, 'sort' => 'pcs_desc'];
        $this->get(route('export.stock.index', $params + ['stock_page' => 2]))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->pluck('box_number')->all() === ['00000002', '00000001'])
            ->assertSee('aria-sort="descending"', false)
            ->assertSee('sort=pcs_asc', false);
        $this->get(route('export.stock.index', ['sort' => 'box_number_asc']))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->first()->box_number === '00000001');
        $this->get(route('export.stock.index', ['sort' => 'not_a_column_desc']))->assertOk()
            ->assertViewHas('filters', fn ($filters) => $filters['sort'] === '');
    }

    public function test_pallet_headers_sort_grouped_totals_categories_and_physical_locations(): void
    {
        $two = $this->plannedPallet('SORT-C', 2);
        $ten = $this->plannedPallet('SORT-A', 10);
        $ten->plannedPallet->update(['ready_at' => now()]);
        $large = $this->box('00000031', $two, ['pcs_quantity' => 90]);
        $this->box('00000032', $ten, ['pcs_quantity' => 10]);
        $this->box('00000033', $ten, ['pcs_quantity' => 20]);
        $this->box('00000034', extra: ['pcs_quantity' => 5]);

        foreach ([
            'pallet_asc' => [$two->id, $ten->id, null],
            'pallet_desc' => [$ten->id, $two->id, null],
            'location_asc' => [$ten->id, $two->id, null],
            'location_desc' => [$two->id, $ten->id, null],
            'total_pcs_desc' => [$two->id, $ten->id, null],
            'total_box_desc' => [$ten->id, null, $two->id],
            'category_desc' => [$ten->id, null, $two->id],
        ] as $sort => $order) {
            $this->get(route('export.stock.index', ['mode' => 'pallet', 'sort' => $sort]))->assertOk()
                ->assertViewHas('palletGroups', fn ($groups) => $groups->pluck('current_pallet_id')->all() === $order);
        }

        $this->get(route('export.stock.index', ['sort' => 'location_asc']))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->pluck('box_number')->all() === ['00000032', '00000033', '00000031', '00000034']);
        $this->commit($large, null, 'SORT-STATUS')->palletPlan->pallets()->first()->update(['ready_at' => now()]);
        $this->get(route('export.stock.index', ['sort' => 'status_desc']))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->first()->box_number === $large->box_number);
    }

    public function test_sorting_pallet_contents_keeps_the_overview_sort_in_the_back_link(): void
    {
        $pallet = $this->pallet('SORT-PC');
        $this->box('00000041', $pallet);
        $this->box('00000042', $pallet);
        $params = ['pallet' => $pallet, 'mode' => 'pallet', 'sort' => 'total_pcs_desc', 'box_sort' => 'box_number_desc'];
        $this->get(route('export.stock.pallet-boxes', $params))->assertOk()
            ->assertViewHas('boxes', fn ($boxes) => $boxes->pluck('box_number')->all() === ['00000042', '00000041'])
            ->assertSee('sort=total_pcs_desc', false)
            ->assertSee('box_sort=box_number_asc', false);
        $html = $this->getJson(route('export.stock.pallet-boxes', $params))->assertOk()->json('html');
        $this->assertStringContainsString('aria-sort="descending"', $html);
    }
}
