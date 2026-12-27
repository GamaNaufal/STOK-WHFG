<?php

namespace Tests\Feature;

use App\Exports\AuditTrailExport;
use App\Models\{AuditLog, Box, DeliveryOrder, Pallet, PartSetting, StockLocation, User};
use App\Services\{AuditReadIndexer, AuditService, AuditTrailActivities};
use App\Support\{AuditCatalog, AuditPickingReview};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditOperationalDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_picking_preserves_exact_quantity_evidence_even_after_inventory_changes(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator', 'name' => 'Rina']);
        $order = DeliveryOrder::create(['sales_user_id' => $operator->id, 'customer_name' => 'Customer uji',
            'delivery_date' => today()->addDay(), 'status' => 'approved']);
        $order->items()->create(['part_number' => 'P-01', 'quantity' => 60, 'fulfilled_quantity' => 0]);
        PartSetting::create(['part_number' => 'P-01', 'qty_box' => 100]);
        $pallet = Pallet::create(['pallet_number' => 'PL-01']);
        StockLocation::create(['pallet_id' => $pallet->id, 'warehouse_location' => 'A01', 'stored_at' => now()]);
        $dates = [];
        foreach ([40, 30, 30, 30] as $i => $pcs) {
            $number = '0000004'.($i + 1);
            $dates[] = $date = today()->subDays(5 - $i);
            $box = Box::create(['box_number' => $number, 'part_number' => 'P-01', 'pcs_quantity' => $pcs,
                'qty_box' => 100, 'qr_code' => $number, 'is_not_full' => true, 'user_id' => $operator->id, 'created_at' => $date]);
            $pallet->boxes()->attach($box);
        }
        $id = $this->actingAs($operator)->postJson(route('delivery.pick.start', $order))->assertOk()->json('session_id');
        $start = AuditLog::where('action', 'started')->sole();
        $line = $start->getNewValuesArray()['fifo'][0];
        $this->assertSame(4, $line['eligible']);
        $this->assertSame(['combination', 'selected', 'selected'], array_column($line['rows'], 'decision'));
        foreach (['00000043', '00000042'] as $number) {
            $this->postJson(route('delivery.pick.scan.submit', $id), ['box_number' => $number])->assertOk();
        }
        $this->postJson(route('delivery.pick.complete', $id))->assertOk()->assertJson(['success' => true]);
        $log = AuditLog::where('type', 'stock_withdrawal')->sole();
        $data = $log->getNewValuesArray();
        $this->assertSame('Rina', $data['boxes'][0]['scanner']);
        $this->assertSame($dates[1]->toDateTimeString(), $data['boxes'][0]['stored_at']);
        Box::query()->update(['created_at' => now()]);
        $supervisor = User::factory()->create(['role' => 'supervisi']);
        $this->actingAs($supervisor)->get(route('audit.show', $log))->assertOk()
            ->assertSee('Sesuai aturan FIFO dan daftar picking')->assertSee('sisa 20 PCS')
            ->assertSee($dates[0]->format('d/m/Y'))->assertSee('00000041')->assertSee('PL-01')->assertSee('Scan final');
        $this->get(route('audit.show', $start))->assertOk()->assertSee('Dasar pemilihan FIFO');
        $incomplete = clone $start;
        $plan = $start->getNewValuesArray();
        array_shift($plan['fifo'][0]['rows']);
        $incomplete->new_values = json_encode($plan);
        $this->assertStringContainsString('belum dapat', AuditPickingReview::for($log, $incomplete)['status']);
        $inconsistent = clone $start;
        $plan = $start->getNewValuesArray();
        $plan['fifo'][0]['rows'][0]['pcs_quantity'] = 30;
        $inconsistent->new_values = json_encode($plan);
        $this->assertStringContainsString('belum dapat', AuditPickingReview::for($log, $inconsistent)['status']);
        $data['boxes'][0]['identity_cycle']++;
        $log->new_values = json_encode($data);
        $this->assertStringContainsString('Perlu ditinjau', AuditPickingReview::for($log, $start)['status']);
        $this->assertStringContainsString('belum dapat', AuditPickingReview::for($log, null)['status']);
    }

    public function test_allocated_box_has_priority_over_older_unassigned_stock(): void
    {
        $rows = [];
        foreach ([true, false] as $i => $assigned) {
            $rows[] = ['box_id' => $i + 1, 'box_number' => '0000000'.($i + 1), 'identity_cycle' => 1, 'part_number' => 'P1',
                'stored_at' => $assigned ? '2026-11-03 09:00:00' : '2026-10-01 08:00:00', 'pcs_quantity' => 60, 'assigned' => $assigned,
                'remaining' => $assigned ? 60 : 0, 'decision' => $assigned ? 'selected' : 'assignment'];
        }
        $start = AuditService::record('delivery_pick', 'started', 'DeliveryPickSession', 12, null, [], [
            'delivery_order_id' => 5, 'box_count' => 1, 'fifo' => [
                ['part_number' => 'P1', 'eligible' => 2, 'compared' => 2, 'required' => 60, 'rows' => $rows],
            ],
        ]);
        $log = AuditService::record('stock_withdrawal', 'completed', 'DeliveryPickSession', 12, null, [], [
            'delivery_order_id' => 5, 'total_pcs_quantity' => 60, 'total_box_quantity' => 1, 'boxes' => [$rows[0]],
        ]);
        $result = AuditPickingReview::for($log, $start);
        $this->assertSame('Sesuai aturan FIFO dan daftar picking', $result['status']);
        $this->assertStringContainsString('terpenuhi oleh alokasi DO', $result['tables'][0]['rows'][1][6]);
    }

    public function test_export_delivery_compares_actual_pcs_by_part_without_claiming_fifo_and_preserves_missing_box_dates(): void
    {
        $user = User::factory()->create(['role' => 'supervisi']);
        $log = AuditService::record('export_fulfillment', 'completed', 'ExportDeliveryPlan', 12, $user->id, [
            'items' => [['part_number' => 'P1', 'pcs_quantity' => 80]],
            'boxes' => [['part_number' => 'P1', 'pcs_quantity' => 50, 'box_number' => '00000867', 'reserved_at' => '2026-10-01 04:20:00',
                'owner_customer' => 'Customer A', 'first_received_at' => '2026-09-30 12:12:00', 'picking_required' => true]],
        ], ['plan_code' => 'RD-71', 'total_boxes' => 1]);
        $this->actingAs($user)->get(route('audit.show', $log))->assertOk()->assertSee('FIFO belum dapat diverifikasi')
            ->assertSee('Kebutuhan RD dan realisasi per part')->assertSee('-30')->assertSee('30/09/2026')->assertSee('Customer A')
            ->assertSee('01/10/2026')->assertSee('Wajib picking');
        $legacy = AuditService::record('stock_input', 'created', 'StockInput', 21, $user->id, [], [
            'stored_at' => '2021-01-01 13:00:00', 'boxes' => [['box_number' => '00000345']],
        ]);
        $row = (new AuditTrailExport(collect([$legacy->load('user')])))->collection()->sole();
        $this->assertSame('', $row['Tanggal FIFO']);
        $this->assertSame('00000345', $row['ID Box']);
    }

    public function test_group_scope_and_search_match_history_index_summary_and_export(): void
    {
        $actor = User::factory()->create(['role' => 'supervisi']);
        $log = AuditService::record('stock_withdrawal', 'completed', 'DeliveryPickSession', 77, $actor->id, [], [
            'delivery_order_id' => 37, 'boxes' => [['box_number' => '00007392', 'pcs_quantity' => 50, 'stored_at' => '2026-10-01 11:20:00']],
        ]);
        AuditService::record('delivery_pick', 'completed', 'DeliveryPickSession', 77, $actor->id);
        AuditService::record('stock_withdrawal', 'reversed', 'DeliveryPickSession', 77, $actor->id);
        AuditService::record('delivery_redo', 'redo', 'DeliveryPickSession', 77, $actor->id);
        AuditService::record('export_fulfillment', 'completed', 'ExportDeliveryPlan', 2, $actor->id, [
            'boxes' => [['box_number' => '00000102', 'first_received_at' => '2026-11-13 08:12:00', 'pallet_number' => 4]]]);
        AuditService::record('box_pallet_moved', 'box_moved_batch', 'ExportStockBox', 9, null);
        AuditService::record('stock_opname', 'paused', 'StockOpnameSession', 13, $actor->id);
        $service = app(AuditTrailActivities::class);
        $query = ['scope' => 'domestic', 'process' => 'withdrawal', 'event' => 'out', 'q' => '00007392'];
        $this->assertSame(1, $service->paginateSource($query)->total());
        $index = app(AuditReadIndexer::class);
        $index->begin();
        while ($index->buildBatch(5) > 0) {
        }
        $this->assertSame(1, $service->paginate($query)->total());
        $this->assertSame(1, $service->summary($query)['stock_withdrawals']);
        $this->assertSame(0, $service->summary($query)['delivery_redos']);
        $this->assertSame(2, $service->summary([])['stock_withdrawals']);
        $this->assertSame(1, $service->summary([])['delivery_redos']);
        $this->assertSame(1, $service->paginate(['scope' => 'export', 'process' => 'movement', 'user_id' => 'system'])->total());
        $this->assertSame(0, $service->paginate(['scope' => 'domestic', 'process' => 'movement'])->total());
        $this->assertSame(0, $service->paginate(['process' => 'picking'])->total());
        $this->assertSame(1, $service->paginate(['process' => 'opname', 'event' => 'pause'])->total());
        $this->assertSame(2, $service->exportQuery($query)->count());
        $this->actingAs($actor)->get(route('audit.index', $query + ['with_support' => 1]))->assertOk()
            ->assertSee('1 aktivitas sesuai filter')->assertSee('DO #37')->assertSee('Lepas filter Stok keluar');
        $this->get(route('audit.show', $log))->assertOk()->assertSee('FIFO belum dapat diverifikasi')
            ->assertSee('Stok dikembalikan')->assertSee('01/10/2026');
        $rows = (new AuditTrailExport($service->exportQuery(['process' => 'withdrawal', 'event' => 'out'])->with('user')->get()))->collection();
        $this->assertSame('2026-10-01 11:20:00', $rows->firstWhere('ID Box', '00007392')['Tanggal FIFO']);
        $this->assertSame('2026-11-13 08:12:00', $rows->firstWhere('ID Box', '00000102')['Tanggal FIFO']);
        $this->assertCount(2, $rows->pluck('ID aktivitas')->unique());
        $this->assertCount(3, $rows->pluck('Nomor audit')->unique());
        $this->assertCount(8, AuditCatalog::options());
    }

    public function test_opname_permissions_and_old_unstructured_records_remain_readable(): void
    {
        $user = User::factory()->create(['role' => 'supervisi']);
        $this->actingAs($user);
        $log = AuditService::record('stock_opname', 'completed', 'StockOpnameSession', 1, $user->id, [],
            ['reference' => 'SO-123', 'present' => 100, 'found' => 98, 'missing' => 2, 'duplicates' => 3, 'ng' => 2]);
        $this->get(route('audit.show', $log))->assertOk()->assertSee('98 dari 100 box')->assertSee('Scan duplikat')->assertSee('SO-123');
        $access = AuditService::record('role_feature_access', 'updated', 'RoleFeatureAccess', 2, $user->id,
            ['permissions' => ['stock_input']], ['permissions' => ['audit_download'], 'password' => 'NEVER-SHOW']);
        $this->get(route('audit.show', $access))->assertOk()->assertSee('Izin ditambahkan')->assertSee('Izin dicabut')
            ->assertSee('Unduh audit trail')->assertDontSee('NEVER-SHOW');
        $legacy = AuditLog::create(['type' => 'other', 'action' => 'old_action', 'description' => 'Keterangan arsip', 'new_values' => 'bad legacy']);
        $this->get(route('audit.index', ['type' => 'other', 'action' => 'old_action']))->assertOk()->assertSee('Keterangan arsip');
        $this->get(route('audit.show', $legacy))->assertOk()->assertSee('Keterangan arsip')->assertSee('tidak tercatat');
    }
}
