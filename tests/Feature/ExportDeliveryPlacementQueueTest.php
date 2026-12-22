<?php

namespace Tests\Feature;

use App\Models\{ExportDeliveryPlan, ExportFulfillmentBox, ExportMasterLocation, ExportNotFullRequest, ExportStockBox, PartSetting, RoleFeatureAccess, User};
use App\Services\{ExportDeliveryPlanService, ExportNotFullService, ExportPalletPlanningService, ExportPickingService, ExportStockReceivingService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExportDeliveryPlacementQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->operator = User::factory()->create(['role' => 'export_operator']);
        $this->actingAs($this->operator);
    }

    private function delivery(string $code, array $requirements): ExportDeliveryPlan
    {
        $parts = PartSetting::whereIn('id', collect($requirements)->flatMap(fn ($row) => array_keys($row)))->get()->keyBy('id');
        $items = [];
        $pallets = [];
        foreach ($requirements as $position => $pallet) {
            $location = ExportMasterLocation::create(['code' => $code.'-'.($position + 1)]);
            $rows = [];
            foreach ($pallet as $partId => $quantity) {
                $part = $parts->get($partId);
                $items[$partId] ??= ['part_number' => $part->part_number, 'pcs_quantity' => 0];
                $items[$partId]['pcs_quantity'] += $quantity * $part->qty_box;
                $rows[] = ['part_setting_id' => $partId, 'box_quantity' => $quantity];
            }
            $pallets[] = ['master_location_id' => $location->id, 'items' => $rows];
        }
        $delivery = app(ExportDeliveryPlanService::class)->save(['plan_code' => $code, 'customer_name' => 'Customer '.$code,
            'delivery_deadline' => '2026-12-18', 'source_type' => 'manual', 'items' => array_values($items)], $this->operator);
        app(ExportPalletPlanningService::class)->save($delivery->id, ['revision' => 0, 'delivery_revision' => 1,
            'action' => 'finalize', 'pallets' => $pallets], $this->operator);

        return $delivery->fresh('palletPlan.pallets');
    }

    private function receive(PartSetting $part): ExportStockBox
    {
        return app(ExportStockReceivingService::class)->receive([
            'box_number' => str_pad((string) ++$this->sequence, 8, '0', STR_PAD_LEFT),
            'part_number' => $part->part_number, 'receive_token' => (string) Str::uuid(),
        ], $this->operator);
    }

    private function stock(string $location, ExportStockBox ...$boxes): void
    {
        $location = ExportMasterLocation::create(['code' => $location]);
        $placements = collect($boxes)->map(fn ($box) => ['id' => $box->id, 'revision' => $box->revision,
            'request_token' => (string) Str::uuid(), 'location_id' => $location->id, 'box_limit' => count($boxes)])->all();
        app(ExportStockReceivingService::class)->placeMany($placements, $this->operator);
    }

    public function test_one_of_twenty_two_pallets_can_be_confirmed_placed_and_revised_against_the_same_rd(): void
    {
        $part = PartSetting::create(['part_number' => 'P-STAGED', 'qty_box' => 10]);
        $rd = app(ExportDeliveryPlanService::class)->save(['plan_code' => 'RD-STAGED', 'customer_name' => 'Customer',
            'delivery_deadline' => '2026-12-31', 'source_type' => 'manual',
            'items' => [['part_number' => $part->part_number, 'pcs_quantity' => 30]]], $this->operator);
        $target = ExportMasterLocation::create(['code' => 'STAGED-5']);
        $rows = array_fill(0, 22, ['items' => []]);
        $rows[4] = ['master_location_id' => $target->id, 'items' => [['part_setting_id' => $part->id, 'box_quantity' => 2]]];
        $service = app(ExportPalletPlanningService::class);
        $update = route('export.pallet-plans.update', $rd);
        $confirm = ['action' => 'confirm', 'selected' => 5, 'delivery_revision' => 1];
        $this->putJson($update, $confirm + ['revision' => 0, 'pallets' => $rows])->assertRedirect();
        $plan = $rd->palletPlan()->firstOrFail();
        $pallet = $plan->pallets()->where('position', 5)->firstOrFail();
        $this->assertSame('draft', $plan->status);
        $this->assertNotNull($pallet->confirmed_at);
        $this->assertSame($pallet->id, $plan->reservations()->sole()->export_planned_pallet_id);
        $this->get(route('export.pallet-plans.show', $rd))->assertOk()->assertSee('1 dari 22 pallet dikonfirmasi');
        $queueUrl = route('export.fulfillment.placement-queue', ['delivery' => $rd->id]);
        $this->get($queueUrl)->assertOk()->assertSee('Pallet 5')->assertSee('Menunggu stok')->assertDontSee('Pallet 4');

        $first = $this->receive($part);
        $this->stock('STAGED-SPARE-A', $first);
        $this->assertNull($first->fresh()->fulfillment);
        $second = $this->receive($part);
        $this->stock('STAGED-SPARE-B', $second);
        $notice = $pallet->fulfillmentBoxes()->firstOrFail()->allocationNotice;
        $this->get($queueUrl)->assertOk()->assertSee('Mulai Persiapan');

        $undo = route('export.pallet-plans.unconfirm', [$rd, $pallet]);
        $this->postJson($undo, ['revision' => $plan->revision])->assertRedirect();
        $this->assertNull($first->fresh()->fulfillment);
        $this->assertFalse($plan->reservations()->exists());
        $this->get($queueUrl)->assertOk()->assertDontSee('Pallet 5');
        $this->putJson($update, $confirm + ['revision' => $plan->fresh()->revision, 'pallets' => $service->rows($plan->fresh())])->assertRedirect();
        $plan->refresh();
        $pallet->refresh();
        $notice = $pallet->fulfillmentBoxes()->firstOrFail()->allocationNotice;
        $this->get(route('export.fulfillment.placement.show', [$notice, $pallet]))->assertOk();
        $rows = $service->rows($plan);
        $rows[4]['items'][0]['box_quantity'] = 1;
        $this->putJson($update, ['action' => 'draft', 'revision' => $plan->revision, 'delivery_revision' => 1, 'pallets' => $rows])
            ->assertUnprocessable();

        $picking = app(ExportPickingService::class);
        $picks = $picking->rows($pallet->id, $notice->id, recommendationsOnly: true);
        $this->post(route('export.fulfillment.placement.start', [$notice, $pallet]), ['fingerprint' => $picking->startFingerprint($picks)])->assertRedirect();
        $this->postJson($undo, ['revision' => $plan->revision])->assertUnprocessable();
        $placements = collect([$first, $second])->map(fn ($box) => ['id' => $box->id, 'revision' => $box->fresh()->revision,
            'request_token' => (string) Str::uuid()])->all();
        $this->postJson(route('export.receiving.place-bulk'), ['return_notice' => $notice->id, 'return_pallet' => $pallet->id,
            'delivery_schedule' => true, 'placements_json' => json_encode($placements)])->assertRedirect();
        $this->assertSame(2, $pallet->fulfillmentBoxes()->whereNotNull('placed_at')->count());
        $this->putJson($update, ['action' => 'draft', 'revision' => $plan->revision, 'delivery_revision' => 1,
            'pallets' => $service->rows($plan->fresh())])->assertRedirect();
        $plan->refresh();
        $this->get(route('export.pallet-plans.show', $rd))->assertOk()->assertSee('1 dari 22 pallet dikonfirmasi');
        $this->get(route('export.fulfillment.show', $rd))->assertOk()->assertSee('Perencanaan masih draft.');

        $item = $pallet->items()->sole();
        $revision = route('export.fulfillment.revise', [$rd, $pallet]);
        $apply = route('export.fulfillment.reduce', [$rd, $pallet]);
        $versions = ['revision' => $plan->revision, 'fulfillment_revision' => $pallet->fulfillment_revision];
        $payload = $versions + ['quantities' => [$item->id => 1]];
        $preview = $this->post($revision, $payload)->assertOk()->assertSee($second->box_number)->viewData('preview');
        $return = ExportMasterLocation::create(['code' => 'STAGED-RETURN']);
        $payload += ['fingerprint' => $preview['fingerprint'], 'request_token' => (string) Str::uuid(),
            'destination' => 'location:'.$return->id];
        $this->postJson($apply, $payload)->assertUnprocessable();
        $this->postJson($apply, $payload + ['return_confirmed' => 1])->assertRedirect();
        $this->assertSame($return->id, $second->fresh()->currentPallet->master_location_id);
        $this->assertSame(30, $rd->fresh()->total_pcs);
        $this->assertSame(1, $rd->fresh()->revision);
        $this->assertSame(3, $rd->items()->sole()->box_quantity);

        $plan->refresh();
        $pallet->refresh();
        $payload = ['revision' => $plan->revision, 'fulfillment_revision' => $pallet->fulfillment_revision,
            'quantities' => [$item->id => 2]];
        $preview = $this->post($revision, $payload)->assertOk()->assertSee($second->box_number)->viewData('preview');
        $this->postJson($apply, $payload + ['fingerprint' => $preview['fingerprint'], 'request_token' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame($pallet->id, $second->fresh()->fulfillment->plannedItem->export_planned_pallet_id);

        $plan->refresh();
        $rows = $service->rows($plan);
        $all = ['action' => 'confirm_all', 'revision' => $plan->revision, 'delivery_revision' => 1];
        $this->putJson($update, $all + ['pallets' => $rows])->assertUnprocessable();
        $remainingLocation = ExportMasterLocation::create(['code' => 'STAGED-22']);
        $rows[21]['master_location_id'] = $remainingLocation->id;
        $rows[21]['items'] = [['part_setting_id' => $part->id, 'box_quantity' => 1]];
        $this->putJson($update, $all + ['pallets' => [$rows[4], $rows[21]]])->assertRedirect();
        $this->assertSame('final', $plan->fresh()->status);
        $this->assertSame([5, 22], $plan->pallets()->pluck('position')->all());
        $this->assertSame(2, $plan->pallets()->whereNotNull('confirmed_at')->count());
        $this->assertSame(30, $rd->fresh()->total_pcs);

        $payload = ['revision' => $plan->fresh()->revision, 'fulfillment_revision' => $pallet->fresh()->fulfillment_revision,
            'quantities' => [$item->id => 1]];
        $preview = $this->post($revision, $payload)->assertOk()->viewData('preview');
        $this->assertCount(1, $preview['released']);
        $this->postJson($apply, $payload + ['fingerprint' => $preview['fingerprint'], 'request_token' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame('draft', $plan->fresh()->status);
        $this->assertSame(2, $plan->pallets()->whereNotNull('confirmed_at')->count());
        $this->assertSame(30, $rd->fresh()->total_pcs);
    }

    public function test_receiving_only_lists_stock_and_reserves_a_complete_pallet_after_stock_placement(): void
    {
        $partA = PartSetting::create(['part_number' => 'P-A', 'qty_box' => 10]);
        $partB = PartSetting::create(['part_number' => 'P-B', 'qty_box' => 20]);
        $partC = PartSetting::create(['part_number' => 'P-C', 'qty_box' => 30]);
        $rd = $this->delivery('RD-PREP', [[$partA->id => 1, $partB->id => 1], [$partC->id => 1], [$partC->id => 1]]);
        $another = $this->delivery('RD-EMPTY', [[$partC->id => 1]]);
        $first = $this->receive($partA);
        $this->stock('STK-A', $first);
        $later = $this->receive($partA);
        $this->stock('STK-A-NEXT', $later);
        $b = $this->receive($partB);

        $this->assertDatabaseCount('export_fulfillment_boxes', 0);
        $this->get(route('export.fulfillment.index'))->assertOk()->assertSee(route('export.fulfillment.placement-queue'));
        $this->get(route('export.fulfillment.placement-queue'))->assertOk()
            ->assertSee($rd->plan_code)->assertSee($another->plan_code)->assertSee('1 / 2 box')
            ->assertSee('Belum ada antrean penempatan')->assertDontSee('Mulai Persiapan');
        $this->get(route('export.receiving.index'))->assertOk()->assertSee('Antrean Penempatan ke Stok')
            ->assertViewHas('transactions', fn ($rows) => $rows->total() === 1 && $rows[0]->kind === 'legacy');

        $this->stock('STK-B', $b);
        $notice = $first->fresh()->fulfillment->allocationNotice;
        $this->assertTrue($notice->automatic_preparation);
        $this->assertNotNull($notice->acknowledged_at);
        $this->assertSame([$first->id, $b->id], $notice->boxes()->orderBy('id')->pluck('export_stock_box_id')->all());
        $this->assertNull($later->fresh()->fulfillment);
        $this->get(route('export.receiving.index'))->assertOk()->assertViewHas('transactions', fn ($rows) => $rows->isEmpty());
        $this->get(route('export.fulfillment.placement-queue', ['delivery' => $rd->id]))->assertOk()
            ->assertSee('1 antrean penempatan')->assertSee('2 / 2 box')->assertSee('0 / 1 box')
            ->assertSee('Mulai Persiapan')->assertDontSee($another->plan_code);
    }

    public function test_prep_skips_unit_scans_for_a_whole_source_and_requires_for_a_partial_source(): void
    {
        $part = PartSetting::create(['part_number' => 'P-FIFO', 'qty_box' => 10]);
        $first = [$this->receive($part), $this->receive($part)];
        $this->stock('STK-WHOLE', ...$first);
        $second = [$this->receive($part), $this->receive($part)];
        $this->stock('STK-PARTIAL', ...$second);
        $rd = $this->delivery('RD-FIFO', [[$part->id => 3]]);
        $pallet = $rd->palletPlan->pallets->sole();
        $notice = $pallet->fulfillmentBoxes()->first()->allocationNotice;
        $parameters = ['notice' => $notice, 'pallet' => $pallet];
        $picking = app(ExportPickingService::class);
        $scanUrl = route('export.receiving.picking.scan', ['pallet' => $pallet, 'notice' => $notice->id]);
        $boxToScan = ['box_number' => $second[0]->box_number, 'request_token' => (string) Str::uuid()];
        $this->postJson($scanUrl, $boxToScan)->assertUnprocessable();
        $this->assertNull($second[1]->fresh()->fulfillment);
        $rows = $picking->rows($pallet->id, $notice->id, recommendationsOnly: true);
        $this->assertSame([$second[0]->box_number], $rows->where('requires_scan', true)->pluck('box_number')->all());
        $this->post(route('export.receiving.transactions.start-picking', $parameters), ['fingerprint' => $picking->startFingerprint($rows)])
            ->assertRedirect(route('export.receiving.transactions.recommendation', $parameters));
        $assignments = collect([...$first, $second[0]])->map(fn ($box) => ['id' => $box->id,
            'revision' => $box->fresh()->revision, 'request_token' => (string) Str::uuid()])->all();
        $placement = ['return_notice' => $notice->id, 'return_pallet' => $pallet->id, 'placements_json' => json_encode($assignments)];
        $this->postJson(route('export.receiving.place-bulk'), $placement)->assertUnprocessable();
        $this->assertSame(0, $pallet->fulfillmentBoxes()->whereNotNull('placed_at')->count());
        $this->postJson($scanUrl, $boxToScan)->assertOk()->assertJsonPath('success', true);
        $this->postJson(route('export.receiving.place-bulk'), $placement)->assertRedirect();
        $this->assertSame(3, $pallet->fulfillmentBoxes()->whereNotNull('placed_at')->count());
        $this->assertDatabaseCount('export_stock_movements', 7);
        $this->assertSame(1, ExportFulfillmentBox::whereNotNull('picking_verified_at')->count());
        $this->assertSame($second[0]->fresh()->fulfillment->picking_source_pallet_id, $second[1]->fresh()->current_pallet_id);
    }

    public function test_two_whole_sources_need_no_scans_and_queue_permissions_remain_separate(): void
    {
        $part = PartSetting::create(['part_number' => 'P-WHOLE', 'qty_box' => 10]);
        $first = [$this->receive($part), $this->receive($part)];
        $this->stock('WHOLE-A', ...$first);
        $second = $this->receive($part);
        $this->stock('WHOLE-B', $second);
        $delivery = $this->delivery('RD-WHOLE', [[$part->id => 3]]);
        $pallet = $delivery->palletPlan->pallets->sole();
        $notice = $pallet->fulfillmentBoxes()->firstOrFail()->allocationNotice;
        $picking = app(ExportPickingService::class);
        $rows = $picking->rows($pallet->id, $notice->id);
        $this->assertFalse($rows->contains('requires_scan', true));
        $detail = route('export.fulfillment.placement.show', [$notice, $pallet]);
        $this->get($detail)->assertOk()->assertSee('WHOLE-A')->assertSee('WHOLE-B')->assertSee('Tanpa scan satuan');
        $queue = $this->get(route('export.fulfillment.placement-queue'))->assertOk()->viewData('entries');
        $fingerprint = $queue->sole()['pallets']->sole()['tasks']->sole()['fingerprint'];
        $this->assertSame($picking->startFingerprint($rows), $fingerprint);
        $payload = ['fingerprint' => $fingerprint];
        $start = route('export.fulfillment.placement.start', [$notice, $pallet]);
        $this->post($start, $payload)->assertRedirect($detail);
        $placements = $rows->map(fn ($row) => ['id' => $row->stockBox->id,
            'revision' => $row->stockBox->revision, 'request_token' => (string) Str::uuid()])->all();
        $this->postJson(route('export.receiving.place-bulk'), ['return_notice' => $notice->id, 'return_pallet' => $pallet->id,
            'delivery_schedule' => true, 'placements_json' => json_encode($placements)])->assertRedirect($detail);
        $this->assertSame(3, $pallet->fulfillmentBoxes()->whereNotNull('placed_at')->count());
        $this->assertDatabaseCount('export_picking_scans', 0);

        $access = RoleFeatureAccess::create(['role' => 'export_operator', 'permissions' => ['export_stock_input']]);
        $this->get(route('export.fulfillment.placement-queue'))->assertForbidden();
        $this->post($start, $payload)->assertForbidden();
        $this->get(route('export.receiving.index'))->assertOk();
        $access->update(['permissions' => ['export_fulfillment']]);
        $this->get(route('export.fulfillment.placement-queue'))->assertOk();
        $this->post($start, $payload)->assertForbidden();
    }

    public function test_not_full_preparation_leaves_the_oldest_full_box_for_unreserved_delivery_demand(): void
    {
        $part = PartSetting::create(['part_number' => 'P-SPLIT', 'qty_box' => 80]);
        $delivery = app(ExportDeliveryPlanService::class)->save(['plan_code' => 'RD-SPLIT', 'customer_name' => 'Customer Split',
            'delivery_deadline' => '2026-12-18', 'source_type' => 'manual', 'items' => [['part_number' => $part->part_number, 'pcs_quantity' => 100]]], $this->operator);
        $target = ExportMasterLocation::create(['code' => 'SPLIT-TARGET']);
        app(ExportPalletPlanningService::class)->save($delivery->id, ['revision' => 0, 'delivery_revision' => 1, 'action' => 'finalize',
            'pallets' => [['master_location_id' => $target->id, 'items' => [
                ['part_setting_id' => $part->id, 'pcs_per_box' => 80, 'box_quantity' => 1],
                ['part_setting_id' => $part->id, 'pcs_per_box' => 20, 'box_quantity' => 1],
            ]]]], $this->operator);
        $first = $this->receive($part);
        $this->stock('SPLIT-STOCK-A', $first);
        $request = ExportNotFullRequest::where('export_delivery_plan_id', $delivery->id)->sole();
        $warehouse = User::factory()->create(['role' => 'admin_warehouse']);
        $data = ['revision' => $request->revision, 'mode' => 'split', 'box_number' => '90000001', 'notes' => 'Siapkan 20 PCS'];
        $service = app(ExportNotFullService::class);
        try {
            $service->prepare($request->id, $data, $warehouse);
            $this->fail('The only full box is needed by the delivery.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('Tidak tersedia box penuh', $error->getMessage());
        }

        $second = $this->receive($part);
        $this->stock('SPLIT-STOCK-B', $second);
        $service->prepare($request->id, $data, $warehouse);
        $this->assertEquals($second->id, $request->fresh()->preparation['source_box_id']);
        $this->assertDatabaseCount('export_fulfillment_boxes', 0);
    }
}
