<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Box;
use App\Models\ExportCustomer;
use App\Models\ExportDeliveryPlan;
use App\Models\ExportMasterLocation;
use App\Models\ExportNotFullRequest;
use App\Models\PartSetting;
use App\Models\ExportStockBox;
use App\Models\User;
use App\Services\ExportBoxRequirements;
use App\Services\ExportDeliveryPlanService;
use App\Services\ExportFulfillmentCompletionService;
use App\Services\ExportFulfillmentService;
use App\Services\ExportNotFullService;
use App\Services\ExportPalletPlanningService;
use App\Services\ExportStockAllocationNoticeService;
use App\Services\ExportStockReceivingService;
use App\Services\OperationalDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExportNotFullWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SeedsExistingExportStock;

    private User $admin;

    private User $warehouse;

    private User $supervisor;

    private User $operator;

    private PartSetting $part;

    private int $sequence = 0;

    private int $plans = 0;

    private int $places = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-10-31 10:00:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->warehouse = User::factory()->create(['role' => 'admin_warehouse']);
        $this->supervisor = User::factory()->create(['role' => 'supervisi']);
        $this->operator = User::factory()->create(['role' => 'export_operator']);
        $this->part = PartSetting::create(['part_number' => '99', 'qty_box' => 80]);
        $this->actingAs($this->operator);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function delivery(int $pcs = 100): ExportDeliveryPlan
    {
        return app(ExportDeliveryPlanService::class)->save(['plan_code' => 'NF-'.++$this->plans, 'customer_name' => 'Customer NF',
            'delivery_deadline' => '2026-11-03', 'source_type' => 'manual', 'items' => [['part_number' => '99', 'pcs_quantity' => $pcs]]], $this->operator);
    }

    private function finalize(ExportDeliveryPlan $d): ExportDeliveryPlan
    {
        $loc = ExportMasterLocation::create(['code' => 'NF-LOC-'.++$this->places]);
        $rows = ExportBoxRequirements::catalog($d)->map(fn ($r) => ['part_setting_id' => $r['part_setting_id'], 'pcs_per_box' => $r['pcs_per_box'], 'box_quantity' => $r['required']])->values()->all();
        $plan = app(ExportPalletPlanningService::class)->save($d->id, ['revision' => $d->palletPlan?->revision ?? 0, 'delivery_revision' => $d->revision,
            'action' => 'finalize', 'pallets' => [['master_location_id' => $loc->id, 'items' => $rows]]], $this->operator);
        $notice = $this->seedLegacyExportReview($plan, $this->operator);
        app(ExportStockAllocationNoticeService::class)->acknowledge($d->id, $notice->id, $plan->revision, $this->operator);

        return $d->fresh('palletPlan.pallets.items');
    }

    private function full(int $days = 1): ExportStockBox
    {
        $s = app(ExportStockReceivingService::class);
        $box = $s->receive(['box_number' => str_pad((string) ++$this->sequence, 8, '0', STR_PAD_LEFT), 'part_number' => '99', 'receive_token' => (string) Str::uuid()], $this->operator, false, now()->subDays($days));
        $loc = ExportMasterLocation::create(['code' => 'SPARE-'.++$this->places]);

        $this->storeExistingExportBoxes(collect([$box]), $this->operator, $loc);
        return $box->fresh();
    }

    private function payload(ExportDeliveryPlan $delivery, array $changes = []): array
    {
        return $changes + [
            'delivery_id' => $delivery->id,
            'pallet_id' => $delivery->palletPlan->pallets->first()->id,
            'request_type' => 'supplement',
            'box_number' => '90000001',
            'part_number' => $this->part->part_number,
            'pcs_quantity' => 20,
            'notes' => 'Box sudah dikemas sesuai kebutuhan.',
        ];
    }

    private function submit(ExportDeliveryPlan $delivery, array $changes = []): ExportNotFullRequest
    {
        return app(ExportNotFullService::class)->submit($this->payload($delivery, $changes), $this->warehouse);
    }

    private function approve(ExportNotFullRequest $r): void
    {
        app(ExportNotFullService::class)->approve($r->id, ['revision' => $r->fresh()->revision, 'physical_confirmed' => 1], $this->supervisor);
    }

    private function invalid(callable $work, string $message = ''): void
    {
        try {
            $work();
            $this->fail('Expected validation failure.');
        } catch (ValidationException $e) {
            if ($message) {
                $this->assertStringContainsString($message, implode(' ', array_merge(...array_values($e->errors()))));
            }
        }
    }

    public function test_excel_save_alert_and_retry_do_not_duplicate_requests(): void
    {
        $data = ['request_token' => (string) Str::uuid(), 'plan_code' => 'NF-HTTP', 'customer_name' => 'Excel Customer', 'delivery_deadline' => '2026-11-03',
            'source_type' => 'excel', 'source_name' => 'input.xlsx', 'reviewed' => 1, 'items' => [['part_number' => '99', 'pcs_quantity' => 100]]];
        $this->post(route('export.delivery-plans.store'), $data)->assertRedirect()->assertSessionHas('success', fn ($s) => str_contains($s, 'Pengajuan dapat dibuat'));
        $this->post(route('export.delivery-plans.store'), $data)->assertRedirect();
        $this->assertDatabaseCount('export_not_full_requests', 0);
        $this->assertDatabaseCount('export_delivery_plans', 1);
    }

    public function test_pallet_plan_requires_separate_exact_full_and_not_full_allocations(): void
    {
        $d = $this->delivery();
        $loc = ExportMasterLocation::create(['code' => 'BAD-ALLOC']);
        $this->invalid(fn () => app(ExportPalletPlanningService::class)->save($d->id, ['revision' => 0, 'delivery_revision' => 1, 'action' => 'finalize',
            'pallets' => [['master_location_id' => $loc->id, 'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => 2]]]]], $this->operator), 'Alokasi');
        $d = $this->finalize($d);
        $items = $d->palletPlan->pallets->sole()->items;
        $this->assertSame([20, 80], $items->pluck('pcs_per_box')->sort()->values()->all());
        $this->assertSame(2, (int) $items->sum('box_quantity'));
        $this->get(route('export.pallet-plans.edit', $d))->assertRedirect();
        $this->get(route('export.pallet-plans.show', $d))->assertOk()->assertSee('Not Full 20 PCS');
    }

    public function test_external_approval_creates_and_places_exact_not_full_without_a_second_receipt(): void
    {
        $d = $this->finalize($this->delivery());
        $r = $this->submit($d);
        $this->assertDatabaseCount('export_stock_boxes', 0);
        $rev = $r->fresh()->revision;
        $this->approve($r);
        $b = $r->fresh()->stockBox;
        $target = $b->fulfillment->plannedItem;
        $this->assertTrue($b->is_not_full);
        $this->assertSame(20, $b->pcs_quantity);
        $this->assertSame('stored', $b->state);
        $this->assertSame($target->pallet->master_location_id, $b->currentPallet->master_location_id);
        $this->assertNotNull($b->fulfillment->placed_at);
        $this->assertFalse($b->fulfillment->picking_required);
        $this->assertSame(1, (int) app(ExportFulfillmentService::class)->overview()->sole()->fulfilled_boxes);
        app(ExportNotFullService::class)->approve($r->id, ['revision' => $rev, 'physical_confirmed' => 1], $this->supervisor);
        $this->assertDatabaseCount('export_stock_boxes', 1);
        $this->invalid(fn () => app(ExportStockReceivingService::class)->receive(['box_number' => $b->box_number, 'part_number' => '99', 'receive_token' => (string) Str::uuid()], $this->operator), 'sudah tercatat');
        $p = $target->pallet;
        $this->invalid(fn () => app(ExportFulfillmentCompletionService::class)->ready($d->id, $p->id, ['revision' => 1, 'fulfillment_revision' => 1, 'location_id' => $p->master_location_id, 'request_token' => (string) Str::uuid()], $this->operator), 'harus terpenuhi');
    }

    public function test_existing_exact_not_full_is_reserved_fifo_and_keeps_normal_placement_queue(): void
    {
        $this->full(6);
        $this->full(5);
        foreach ([4, 2] as $i => $days) {
            $b = ExportStockBox::create(['box_number' => '8000000'.($i + 1), 'part_setting_id' => $this->part->id, 'part_number' => '99', 'pcs_quantity' => 20,
                'standard_pcs_quantity' => 80, 'is_not_full' => true, 'origin' => 'external', 'state' => 'received', 'receive_token' => (string) Str::uuid(), 'first_received_at' => now()->subDays($days), 'received_by' => $this->admin->id]);
            $loc = ExportMasterLocation::create(['code' => 'PARTIAL-'.$i]);
            $this->storeExistingExportBoxes(collect([$b]), $this->admin, $loc);
        }
        $d = $this->finalize($this->delivery());
        $target = $d->palletPlan->pallets->sole()->items->firstWhere('pcs_per_box', 20);
        $this->assertSame('80000001', $target->fulfillmentBoxes()->sole()->box_number);
        $this->invalid(fn () => $this->submit($d), 'Alokasi ini sudah terisi');
        $this->assertDatabaseCount('export_stock_boxes', 4);
    }

    public function test_reducing_partial_requirement_returns_20_pcs_and_preserves_approval_history(): void
    {
        $d = $this->finalize($this->delivery());
        $r = $this->submit($d);
        $this->approve($r);
        $p = $d->palletPlan->pallets->sole();
        $partial = $p->items->firstWhere('pcs_per_box', 20);
        $full = $p->items->firstWhere('pcs_per_box', 80);
        $service = app(ExportFulfillmentCompletionService::class);
        $preview = $service->reduction($p, [$full->id => 1, $partial->id => 0]);
        $loc = ExportMasterLocation::create(['code' => 'NF-RETURN']);
        $service->reduce($d->id, $p->id, ['revision' => 1, 'fulfillment_revision' => 1, 'request_token' => (string) Str::uuid(), 'quantities' => $preview['quantities'],
            'fingerprint' => $preview['fingerprint'], 'destination' => 'location:'.$loc->id, 'return_confirmed' => 1], $this->operator);
        $this->assertSame(80, $d->fresh()->total_pcs);
        $this->assertSame(1, $d->fresh()->total_boxes);
        $this->assertSame(0, $d->fresh()->items->sole()->not_full_pcs);
        $this->assertSame('approved', $r->fresh()->status);
        $this->assertSame(20, $r->fresh()->stockBox->pcs_quantity);
        $this->assertSame($loc->id, $r->fresh()->stockBox->currentPallet->master_location_id);
    }

    public function test_pending_number_cannot_enter_normal_receiving_and_rejects_domestic_identity(): void
    {
        $d = $this->finalize($this->delivery());
        Box::create(['box_number' => '90000001', 'part_number' => 'LOCAL', 'pcs_quantity' => 80, 'qty_box' => 80, 'qr_code' => 'LOCAL-NF', 'user_id' => $this->admin->id, 'expired_status' => 'active']);
        $this->invalid(fn () => $this->submit($d), 'Lokal');
        $r = $this->submit($d, ['box_number' => '90000002']);
        $this->invalid(fn () => app(ExportStockReceivingService::class)->receive(['box_number' => '90000002', 'part_number' => '99', 'receive_token' => (string) Str::uuid()], $this->operator), 'menunggu persetujuan');
        $this->approve($r);
        $this->assertDatabaseCount('boxes', 1);
        $this->assertDatabaseCount('export_stock_boxes', 1);
    }

    public function test_opname_blocks_export_not_full_approval_only_in_export_scope(): void
    {
        $request = $this->submit($this->finalize($this->delivery()));
        $service = app(\App\Services\StockOpnameService::class);
        $service->start('domestic', (string) Str::uuid(), $this->admin);
        $export = $service->start('export', (string) Str::uuid(), $this->operator);
        $url = route('box-not-full.export.approve', $request);
        $data = ['revision' => $request->fresh()->revision, 'physical_confirmed' => 1];
        $this->actingAs($this->supervisor)->postJson($url, $data)
            ->assertJsonValidationErrors('stock_opname')->assertSee($export->code);
        $this->assertSame('pending', $request->fresh()->status);
        $service->finish($export->id, $this->operator);
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_full_and_not_full_boxes_can_complete_one_pallet_and_ship_with_exact_pcs(): void
    {
        $box = $this->full(2);
        $d = $this->finalize($this->delivery());
        $r = $this->submit($d);
        $this->assertSame(1, ExportNotFullRequest::pending()->count());
        $this->approve($r);
        $this->assertSame(0, ExportNotFullRequest::pending()->count());
        $p = $d->palletPlan->pallets->sole();
        $picking = app(\App\Services\ExportPickingService::class);
        $noticeId = $box->fulfillment()->sole()->allocation_notice_id;
        $picking->start($p->id, $noticeId, $picking->startFingerprint($picking->rows($p->id, $noticeId)), $this->operator);
        app(ExportStockReceivingService::class)->place($box->id, ['revision' => $box->fresh()->revision, 'request_token' => (string) Str::uuid()], $this->operator);
        $completion = app(ExportFulfillmentCompletionService::class);
        $completion->ready($d->id, $p->id, ['revision' => 1, 'fulfillment_revision' => 1, 'request_token' => (string) Str::uuid(), 'location_id' => $p->master_location_id], $this->operator);
        $completion->complete($d->id, ['revision' => 1, 'request_token' => (string) Str::uuid()], $this->operator);
        $this->assertSame('completed', ExportDeliveryPlan::withTrashed()->find($d->id)->status);
        $this->assertDatabaseCount('export_stock_boxes', 2);
        $this->assertSame(0, ExportStockBox::count());
        $data = app(OperationalDashboardService::class)->build(Request::create('/', 'GET', ['scope' => 'export', 'period' => 'all']));
        $this->assertSame(2, (int) $data['domains']['export']['outbound']->boxes);
        $this->assertSame(100, (int) $data['domains']['export']['outbound']->pcs);
    }

    public function test_reducing_full_box_retains_only_20_pcs_requirement(): void
    {
        $d = $this->finalize($this->delivery());
        $r = $this->submit($d);
        $this->approve($r);
        $p = $d->palletPlan->pallets->sole();
        $partial = $p->items->firstWhere('pcs_per_box', 20);
        $full = $p->items->firstWhere('pcs_per_box', 80);
        $s = app(ExportFulfillmentCompletionService::class);
        $preview = $s->reduction($p, [$full->id => 0, $partial->id => 1]);
        $s->reduce($d->id, $p->id, ['revision' => 1, 'fulfillment_revision' => 1, 'request_token' => (string) Str::uuid(), 'quantities' => $preview['quantities'], 'fingerprint' => $preview['fingerprint']], $this->operator);
        $this->assertSame(20, $d->fresh()->total_pcs);
        $this->assertSame(1, $d->fresh()->total_boxes);
        $this->assertSame(20, $d->fresh()->items->sole()->not_full_pcs);
        $this->assertSame('approved', $r->fresh()->status);
        $this->assertDatabaseCount('export_not_full_requests', 1);
    }

    public function test_cancel_returns_partial_stock_and_closes_pending_application(): void
    {
        $d = $this->finalize($this->delivery());
        $r = $this->submit($d);
        $this->approve($r);
        $s = app(ExportFulfillmentCompletionService::class);
        $pending = $this->submit($d, ['box_number' => '90000002', 'request_type' => 'additional']);
        $preview = $s->cancellation($d);
        $loc = ExportMasterLocation::create(['code' => 'CANCEL-NF']);
        $s->cancel($d->id, ['revision' => 1, 'request_token' => (string) Str::uuid(), 'fingerprint' => $preview['fingerprint'], 'reason' => 'Customer cancelled',
            'destination' => 'location:'.$loc->id, 'return_confirmed' => 1], User::factory()->create(['role' => 'admin']));
        $this->assertSame('approved', $r->fresh()->status);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame(20, ExportStockBox::sole()->pcs_quantity);
        $this->assertSame(0, ExportNotFullRequest::pending()->count());
    }

    public function test_submission_form_lists_only_confirmed_pallets_of_selected_rd_and_checks_permissions(): void
    {
        $delivery = $this->delivery();
        $confirmed = ExportMasterLocation::create(['code' => 'NF-CONFIRMED']);
        $draft = ExportMasterLocation::create(['code' => 'NF-DRAFT']);
        $plan = app(ExportPalletPlanningService::class)->save($delivery->id, [
            'action' => 'confirm', 'selected' => 1, 'revision' => 0, 'delivery_revision' => 1,
            'pallets' => [
                ['master_location_id' => $confirmed->id, 'items' => [['part_setting_id' => $this->part->id, 'pcs_per_box' => 20, 'box_quantity' => 1]]],
                ['master_location_id' => $draft->id, 'items' => [['part_setting_id' => $this->part->id, 'pcs_per_box' => 80, 'box_quantity' => 1]]],
            ],
        ], $this->operator);
        $this->assertSame('draft', $plan->status);
        $other = $this->finalize($this->delivery(20))->palletPlan->pallets->sole();
        $delivery->refresh();
        $store = route('box-not-full.export.store');
        $this->actingAs($this->warehouse)->get(route('box-not-full.create', ['scope' => 'export', 'delivery_id' => $delivery->id]))
            ->assertOk()->assertSee('NF-CONFIRMED')->assertDontSee('NF-DRAFT')->assertDontSee($other->location_code)
            ->assertSee('Pelengkap')->assertSee('Tambahan Order');
        $this->postJson($store, $this->payload($delivery, ['pallet_id' => $plan->pallets->last()->id]))
            ->assertJsonValidationErrors('pallet_id');
        $this->postJson($store, $this->payload($delivery, ['pallet_id' => $other->id]))
            ->assertJsonValidationErrors('pallet_id');
        $this->postJson($store, $this->payload($delivery, ['box_number' => '123']))
            ->assertJsonValidationErrors('box_number');
        $this->post($store, $this->payload($delivery))->assertRedirect();
        $record = ExportNotFullRequest::sole();
        $approve = route('box-not-full.export.approve', $record);
        $this->postJson($approve, ['revision' => 1, 'physical_confirmed' => 1])->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('box-not-full.approvals', ['scope' => 'export']))
            ->assertOk()->assertSee('90000001')->assertSee('Menunggu persetujuan');
        $this->get(route('box-not-full.export.show', $record))->assertOk()->assertSee('Setujui dan catat penempatan');
        $this->postJson($approve, ['revision' => 1])->assertJsonValidationErrors('physical_confirmed');
        $this->post($approve, ['revision' => 1, 'physical_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame($confirmed->id, $record->fresh()->stockBox->currentPallet->master_location_id);
        $this->actingAs($this->operator)->get(route('box-not-full.export.show', $record))->assertForbidden();
    }

    public function test_supplement_needs_exact_existing_allocation_and_reserves_its_slot_until_decision(): void
    {
        $delivery = $this->finalize($this->delivery());
        $pallet = $delivery->palletPlan->pallets->sole();
        $this->invalid(fn () => $this->submit($delivery, ['pcs_quantity' => 21]), 'alokasi awal');
        $request = $this->submit($delivery);
        $this->invalid(fn () => $this->submit($delivery, ['box_number' => '90000002']), 'menunggu persetujuan');
        $this->invalid(fn () => app(\App\Services\ExportPickingService::class)->start($pallet->id, 1, '', $this->operator), 'persetujuan Box Not Full');
        $this->invalid(fn () => app(ExportFulfillmentCompletionService::class)->ready($delivery->id, $pallet->id, [
            'revision' => $delivery->palletPlan->revision, 'fulfillment_revision' => $pallet->fulfillment_revision,
            'request_token' => (string) Str::uuid(),
        ], $this->operator), 'persetujuan Box Not Full');
        app(ExportNotFullService::class)->reject($request->id, ['revision' => $request->revision, 'reason' => 'Jumlah aktual belum sesuai.'], $this->supervisor);
        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertDatabaseCount('export_stock_boxes', 0);
        $this->assertSame(100, $delivery->fresh()->total_pcs);
        $this->assertSame('pending', $this->submit($delivery)->status);
    }

    public function test_additional_order_updates_exact_composition_and_pallet_for_existing_or_new_part(): void
    {
        $delivery = $this->finalize($this->delivery());
        $customer = ExportCustomer::create(['code' => 'NF-CUSTOMER', 'name' => $delivery->customer_name]);
        $delivery->customerLink()->create(['export_customer_id' => $customer->id]);
        $new = PartSetting::create(['part_number' => 'NF-NEW-PART', 'qty_box' => 40]);
        $first = $this->submit($delivery, ['request_type' => 'additional']);
        $second = $this->submit($delivery, [
            'request_type' => 'additional', 'box_number' => '90000002', 'part_number' => $new->part_number, 'pcs_quantity' => 7,
        ]);
        $this->assertSame(100, $delivery->fresh()->total_pcs);
        $this->assertDatabaseCount('export_stock_boxes', 0);
        $this->approve($first);
        $this->approve($second);
        $delivery->refresh();
        $pallet = $delivery->palletPlan->pallets()->sole();
        $this->assertSame(127, $delivery->total_pcs);
        $this->assertSame(4, $delivery->total_boxes);
        $this->assertSame($delivery->revision, $delivery->palletPlan->delivery_revision);
        $this->assertSame('final', $delivery->palletPlan->status);
        $this->assertSame(2, $pallet->items()->where('pcs_per_box', 20)->sole()->box_quantity);
        $this->assertSame(1, $pallet->items()->where('part_setting_id', $new->id)->sole()->box_quantity);
        $this->assertSame(2, ExportBoxRequirements::catalog($delivery)[ExportBoxRequirements::key($this->part->id, 20)]['required']);
        $this->assertSame(7, $second->fresh()->stockBox->pcs_quantity);
        $this->assertSame($customer->id, $second->fresh()->stockBox->customerReservation->export_customer_id);
        $this->assertSame($pallet->id, $second->fresh()->stockBox->fulfillment->plannedItem->export_planned_pallet_id);
        app(ExportNotFullService::class)->approve($second->id, ['revision' => 1, 'physical_confirmed' => 1], $this->supervisor);
        $this->assertSame(127, $delivery->fresh()->total_pcs);
        $this->assertDatabaseCount('export_stock_boxes', 2);
    }

    public function test_failed_placement_rolls_back_additional_rd_pallet_and_inventory_changes(): void
    {
        $delivery = $this->finalize($this->delivery(80));
        $pallet = $delivery->palletPlan->pallets->sole();
        $request = $this->submit($delivery, ['request_type' => 'additional']);
        ExportMasterLocation::whereKey($pallet->master_location_id)->update(['is_occupied' => true]);
        $logs = AuditLog::count();
        $this->invalid(fn () => $this->approve($request));
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(80, $delivery->fresh()->total_pcs);
        $this->assertSame(1, $delivery->fresh()->revision);
        $this->assertSame(1, $pallet->items()->count());
        $this->assertDatabaseCount('export_stock_boxes', 0);
        $this->assertSame($logs, AuditLog::count());
    }
}
