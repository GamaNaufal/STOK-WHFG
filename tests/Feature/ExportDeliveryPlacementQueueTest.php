<?php

namespace Tests\Feature;

use App\Models\{ExportDeliveryPlan, ExportFulfillmentBox, ExportMasterLocation, ExportPalletReturn, ExportPlannedPallet, ExportStockBox, PartSetting, RoleFeatureAccess, User};
use App\Services\{ExportDeliveryPlanService, ExportNotFullService, ExportPalletPlanningService, ExportPalletReturnService, ExportPickingService, ExportStockReceivingService};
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

    private function delivery(string $code, array $requirements, string $action = 'finalize'): ExportDeliveryPlan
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
            'action' => $action, 'pallets' => $pallets], $this->operator);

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

    private function verify(ExportPlannedPallet $pallet, int $noticeId): string
    {
        $picking = app(ExportPickingService::class);
        $rows = $picking->rows($pallet->id, $noticeId, recommendationsOnly: true);
        $url = route('export.receiving.picking.verify', ['pallet' => $pallet, 'notice' => $noticeId]);
        $this->post($url, ['fingerprint' => $picking->startFingerprint($rows)])->assertRedirect();

        return $picking->rows($pallet->id, $noticeId, recommendationsOnly: true)->first()->verification_token;
    }

    public function test_calibration_keeps_fifo_ids_and_reserves_the_two_oldest_for_the_last_pallet(): void
    {
        $part = PartSetting::create(['part_number' => 'PART-99', 'qty_box' => 10]);
        $boxes = fn ($n) => array_map(fn () => $this->receive($part), range(1, $n));
        $this->stock('X', ...$boxes(2));
        $this->stock('Y', ...$boxes(36));
        $this->stock('Z', ...$boxes(36));
        $rd = $this->delivery('RD-XYZ', array_fill(0, 3, [$part->id => 36]), 'confirm_all');
        [$a, $b, $c] = $rd->palletPlan->pallets;
        $sources = fn ($p) => $p->fulfillmentBoxes()->with('stockBox.currentPallet')->get()
            ->countBy(fn ($f) => $f->stockBox->currentPallet->location_code)->sortKeys()->all();
        $this->assertSame(['Y' => 36], $sources($a));
        $this->assertSame(['Z' => 36], $sources($b));
        $this->assertSame(['X' => 2], $sources($c));
        $this->assertSame(range(1, 74), ExportFulfillmentBox::orderBy('export_stock_box_id')->pluck('export_stock_box_id')->all());
        $notice = $c->fulfillmentBoxes()->first()->allocationNotice;
        $picking = app(ExportPickingService::class);
        $fingerprint = $picking->startFingerprint($picking->rows($c->id, $notice->id));
        $this->postJson(route('export.fulfillment.placement.start', [$notice, $c]), compact('fingerprint'))->assertUnprocessable();
        $this->get(route('export.fulfillment.placement.show', [$notice, $c]))->assertOk()
            ->assertSee('Reservasi belum lengkap')->assertDontSee('Mulai Persiapan')->assertDontSee('Cetak panduan');
        $this->get(route('export.fulfillment.placement.print', [$notice, $c]))->assertStatus(409);
        $this->get(route('export.fulfillment.placement-queue'))->assertSee('Menunggu 34 box');
        $other = $this->delivery('RD-FOLLOW', [[$part->id => 2]], 'confirm_all');
        $this->assertSame(0, $other->palletPlan->pallets->sole()->fulfillmentBoxes()->count());
        $this->stock('W', ...$boxes(34));
        $this->assertSame(['W' => 34, 'X' => 2], $sources($c));
        $this->assertSame(['Y' => 36], $sources($a));
        $this->assertSame(['Z' => 36], $sources($b));
        $this->assertSame(36, $picking->rows($c->id, $notice->id)->count());
        $this->assertSame(0, $other->palletPlan->pallets->sole()->fulfillmentBoxes()->count());
        $this->assertDatabaseHas('audit_logs', ['type' => 'export_pallet_plan', 'action' => 'calibrated']);
    }

    public function test_calibration_moves_part_compositions_without_changing_fifo_or_previously_confirmed_pallets(): void
    {
        $a = PartSetting::create(['part_number' => 'CAL-A', 'qty_box' => 10]);
        $b = PartSetting::create(['part_number' => 'CAL-B', 'qty_box' => 20]);
        $this->stock('CA', $this->receive($a), $this->receive($a), $this->receive($a));
        $this->stock('CB', $this->receive($b), $this->receive($b));
        $rd = $this->delivery('RD-CAL', [[$a->id => 1], [$a->id => 1, $b->id => 1], [$a->id => 1, $b->id => 1]], 'draft');
        $planning = app(ExportPalletPlanningService::class);
        $save = fn ($plan, $action) => $planning->save($rd->id, ['revision' => $plan->revision, 'delivery_revision' => 1,
            'action' => $action, 'selected' => 1, 'pallets' => $planning->rows($plan)], $this->operator);
        $plan = $save($rd->palletPlan, 'confirm');
        $before = $plan->pallets->first()->fulfillmentBoxes()->sole()->toArray();
        $plan = $save($plan, 'confirm_all');
        $this->assertSame($before, $plan->pallets->first()->fulfillmentBoxes()->sole()->toArray());
        $this->assertSame([1, 2, 2], $plan->pallets->map(fn ($p) => $p->items->sole()->box_quantity)->all());
        $this->assertSame(2, $plan->pallets->flatMap->items->sum(fn ($i) => $i->part_setting_id === $b->id ? $i->box_quantity : 0));
    }

    public function test_manual_calibration_previews_without_writes_and_can_merge_into_a_new_location(): void
    {
        $a = PartSetting::create(['part_number' => 'MAN-A', 'qty_box' => 10]);
        $b = PartSetting::create(['part_number' => 'MAN-B', 'qty_box' => 20]);
        $this->stock('MIXED', $this->receive($a), $this->receive($b));
        $this->stock('MIXED-B', $this->receive($a), $this->receive($b));
        $rd = $this->delivery('RD-MAN', [[$a->id => 2], [$b->id => 2]]);
        $location = ExportMasterLocation::create(['code' => 'MAN-NEW']);
        $url = route('export.fulfillment.calibration.edit', $rd);
        $this->get(route('export.fulfillment.placement-queue'))->assertSee($url);
        $state = $this->get($url)->assertOk()->assertSee('00000001')->viewData('state');
        $data = ['token' => $state['token'], 'rows' => $state['rows']];
        $this->assertCount(4, $state['boxes']);
        $this->assertSame(4, ExportFulfillmentBox::requiresPickingScan()->count());
        $preview = $this->postJson(route('export.fulfillment.calibration.preview', $rd), $data)->assertOk()->json('rows');
        $numbers = fn ($row) => array_map(fn ($id) => $state['boxes'][$id]['number'], $row['boxes']);
        $this->assertSame(['00000001', '00000002'], $numbers($preview[0]));
        $this->assertSame(['00000001', '00000003'], $numbers($this->get($url)->viewData('state')['rows'][0]));
        $bad = $data;
        $bad['rows'][1]['boxes'][0] = $data['rows'][0]['boxes'][0];
        $this->putJson($url, $bad)->assertUnprocessable();
        $bad['rows'][1]['boxes'][0] = 999;
        $this->putJson($url, $bad)->assertUnprocessable();
        $bad = $data;
        $bad['rows'][1]['location'] = $bad['rows'][0]['location'];
        $this->putJson($url, $bad)->assertUnprocessable();
        $data['rows'] = [['id' => null, 'location' => $location->id, 'boxes' => array_keys($state['boxes']), 'missing' => []]];
        $this->putJson($url, $data)->assertOk();
        $this->putJson($url, $data)->assertUnprocessable();
        $plan = $rd->fresh()->palletPlan;
        $this->assertSame($location->id, $plan->reservations()->sole()->master_location_id);
        $pallet = $plan->pallets()->sole();
        $this->assertEqualsCanonicalizing([2, 2], $pallet->items()->pluck('box_quantity')->all());
        $this->assertSame(4, $pallet->fulfillmentBoxes()->count());
        $this->assertSame(0, ExportFulfillmentBox::requiresPickingScan()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'calibrated']);
        $this->assertSame(2, ExportStockBox::distinct()->count('current_pallet_id'));
        $notice = $pallet->fulfillmentBoxes()->first()->allocationNotice;
        $picking = app(ExportPickingService::class);
        $picking->start($pallet->id, $notice->id, $picking->startFingerprint($picking->rows($pallet->id, $notice->id)), $this->operator);
        $this->verify($pallet, $notice->id);
        $placements = ExportStockBox::all()->map(fn ($box) => ['id' => $box->id, 'revision' => $box->revision,
            'request_token' => (string) Str::uuid()])->all();
        $this->postJson(route('export.receiving.place-bulk'), ['return_notice' => $notice->id, 'return_pallet' => $pallet->id,
            'delivery_schedule' => true, 'placements_json' => json_encode($placements)])->assertRedirect();
        $this->assertSame(4, $pallet->fulfillmentBoxes()->whereNotNull('placed_at')->count());
        $this->assertDatabaseCount('export_picking_scans', 0);
    }

    public function test_calibration_enforces_permissions_partial_slots_and_per_pallet_locks(): void
    {
        $a = PartSetting::create(['part_number' => 'LOCK-A', 'qty_box' => 10]);
        $this->stock('SOURCE', $this->receive($a), $this->receive($a), $this->receive($a));
        $rd = $this->delivery('RD-LOCK', [[$a->id => 1], [$a->id => 1], [$a->id => 2]], 'confirm_all');
        $url = route('export.fulfillment.calibration.edit', $rd);
        $access = RoleFeatureAccess::create(['role' => 'export_operator', 'permissions_version' => 2, 'permissions' => ['export_fulfillment']]);
        $this->get($url)->assertForbidden();
        $this->putJson($url, [])->assertForbidden();
        $this->postJson(route('export.fulfillment.calibration.preview', $rd), [])->assertForbidden();
        $this->get(route('export.fulfillment.placement-queue'))->assertDontSee($url);
        $access->update(['permissions' => ['export_fulfillment', 'export_pallet_calibrate']]);
        $state = $this->get($url)->assertOk()->viewData('state');
        $first = $rd->palletPlan->pallets->first();
        $notice = $first->fulfillmentBoxes()->sole()->allocationNotice;
        $picking = app(ExportPickingService::class);
        $picking->start($first->id, $notice->id, $picking->startFingerprint($picking->rows($first->id, $notice->id)), $this->operator);
        $this->putJson($url, $state)->assertUnprocessable();
        $state = $this->get($url)->assertOk()->viewData('state');
        $this->assertCount(1, $state['locked']);
        $this->assertCount(2, $state['rows']);
        $bad = $state;
        $bad['rows'][1]['missing'] = [];
        $this->putJson($url, $bad)->assertUnprocessable();
        $bad = $state;
        $bad['rows'][0]['id'] = $first->id;
        $this->putJson($url, $bad)->assertUnprocessable();
        [$x, $y] = $state['rows'];
        $state['rows'][0]['location'] = $y['location'];
        $state['rows'][1]['location'] = $x['location'];
        $state['rows'][0]['missing'] = $y['missing'];
        $state['rows'][1]['missing'] = [];
        $this->putJson($url, $state)->assertOk();
        $this->assertNotNull($first->fulfillmentBoxes()->sole()->picking_started_at);
        $this->assertSame($first->master_location_id, $first->fresh()->master_location_id);
        $this->assertSame(2, ExportPlannedPallet::find($x['id'])->items()->sole()->box_quantity);
        $this->assertSame($y['location'], ExportPlannedPallet::find($x['id'])->master_location_id);
    }

    public function test_verification_can_be_cancelled_without_rescan_and_unlocks_both_planning_actions(): void
    {
        $part = PartSetting::create(['part_number' => 'P-VERIFY-CANCEL', 'qty_box' => 10]);
        $rd = $this->delivery('RD-VERIFY-CANCEL', [[$part->id => 1]]);
        $pallet = $rd->palletPlan->pallets->first();
        $box = $this->receive($part);
        $this->stock('VERIFY-SOURCE', $box, $this->receive($part));
        $source = $box->fresh()->current_pallet_id;
        $notice = $box->fresh()->fulfillment->allocation_notice_id;
        $picking = app(ExportPickingService::class);
        $planning = app(ExportPalletPlanningService::class);
        $picking->start($pallet->id, $notice, $picking->startFingerprint($picking->rows($pallet->id, $notice)), $this->operator);
        $this->post(route('export.pallet-plans.revise', [$rd, $pallet]), ['revision' => $rd->palletPlan->revision])
            ->assertRedirect(route('export.pallet-plans.edit', [$rd, 'active' => 1]));
        $this->assertNull($pallet->fresh()->confirmed_at);
        $plan = $rd->palletPlan->fresh();
        $planning->save($rd->id, ['revision' => $plan->revision, 'delivery_revision' => $rd->revision, 'action' => 'confirm',
            'selected' => 1, 'pallets' => $planning->rows($plan)], $this->operator);
        $picking->start($pallet->id, $notice, $picking->startFingerprint($picking->rows($pallet->id, $notice)), $this->operator);
        $token = $this->verify($pallet, $notice);
        $parameters = ['pallet' => $pallet, 'notice' => $notice];
        $revision = ['revision' => $rd->palletPlan->fresh()->revision];
        foreach (['unconfirm', 'revise'] as $action) {
            $this->postJson(route('export.pallet-plans.'.$action, [$rd, $pallet]), $revision)
                ->assertUnprocessable()->assertJsonValidationErrors('picking');
        }
        $scan = ['box_number' => $box->box_number, 'request_token' => (string) Str::uuid(), 'verification_token' => $token];
        $this->postJson(route('export.receiving.picking.scan', $parameters), $scan)->assertOk();
        $this->get(route('export.receiving.picking.show', $parameters))->assertOk()->assertSee('Box sudah dikembalikan');
        $cancel = ['verification_token' => $token, 'fingerprint' => $picking->verificationFingerprint($picking->rows($pallet->id, $notice))];
        $this->postJson(route('export.receiving.picking.cancel-verification', $parameters), $cancel)->assertUnprocessable();
        $this->post(route('export.receiving.picking.cancel-verification', $parameters), $cancel + ['returned' => '1'])->assertRedirect();
        $this->assertSame($source, $box->fresh()->current_pallet_id);
        $this->assertNull($box->fresh()->fulfillment->picking_verified_at);
        $this->postJson(route('export.receiving.picking.scan', $parameters), array_replace($scan, ['request_token' => (string) Str::uuid()]))
            ->assertUnprocessable();
        $this->postJson(route('export.pallet-plans.unconfirm', [$rd, $pallet]), $revision)->assertRedirect();
        $this->assertNull($box->fresh()->fulfillment);
        $this->assertDatabaseCount('export_pallet_returns', 0);
    }

    public function test_revision_keeps_oldest_box_and_blocks_draft_until_returns_are_placed(): void
    {
        $part = PartSetting::create(['part_number' => 'P-RETURN', 'qty_box' => 10]);
        $rd = $this->delivery('RD-RETURN', [[$part->id => 2]]);
        $plan = $rd->palletPlan;
        $pallet = $plan->pallets->first();
        $oldest = $this->receive($part);
        $latest = $this->receive($part);
        $this->stock('RETURN-SOURCE', $oldest, $latest);
        $notice = $oldest->fresh()->fulfillment->allocation_notice_id;
        $picking = app(ExportPickingService::class);
        $picking->start($pallet->id, $notice, $picking->startFingerprint($picking->rows($pallet->id, $notice)), $this->operator);
        $this->verify($pallet, $notice);
        $placements = collect([$oldest, $latest])->map(fn ($box) => ['id' => $box->id, 'revision' => $box->fresh()->revision,
            'request_token' => (string) Str::uuid()])->all();
        $this->postJson(route('export.receiving.place-bulk'), ['return_notice' => $notice, 'return_pallet' => $pallet->id,
            'placements_json' => json_encode($placements)])->assertRedirect();
        $this->post(route('export.fulfillment.ready', [$rd, $pallet]), ['revision' => $plan->revision,
            'fulfillment_revision' => $pallet->fresh()->fulfillment_revision, 'request_token' => (string) Str::uuid(),
            'location_id' => $pallet->master_location_id, 'placement_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertNotNull($pallet->fresh()->ready_at);
        $current = $latest->fresh()->current_pallet_id;
        $this->post(route('export.pallet-plans.revise', [$rd, $pallet]), ['revision' => $plan->revision])->assertRedirect();
        $this->assertNull($pallet->fresh()->ready_at);
        $this->get(route('export.pallet-plans.edit', [$rd, 'active' => 1]))->assertOk()->assertSee('Susunan pallet');

        $planning = app(ExportPalletPlanningService::class);
        $plan->refresh();
        $rows = $planning->rows($plan);
        $rows[0]['items'][0]['box_quantity'] = 1;
        $update = route('export.pallet-plans.update', $rd);
        $draft = ['action' => 'draft', 'revision' => $plan->revision, 'delivery_revision' => $rd->revision, 'pallets' => $rows];
        $this->putJson($update, $draft)->assertRedirect();
        $this->assertNotNull($oldest->fresh()->fulfillment->placed_at);
        $this->assertSame($current, $latest->fresh()->current_pallet_id);
        $return = ExportPalletReturn::with('box')->sole();
        $this->assertSame($latest->id, (int) $return->export_stock_box_id);
        $this->assertFalse(ExportStockBox::eligible()->whereKey($latest->id)->exists());
        $this->assertSame(20, $rd->fresh()->total_pcs);
        $this->get(route('export.fulfillment.placement-queue', ['delivery' => $rd->id]))->assertOk()->assertSeeInOrder(['Antrean Pengembalian', 'RD-RETURN', 'Mulai Penempatan']);
        $this->get(route('export.fulfillment.returns.show', [$rd, 1]))->assertOk()->assertSee($latest->box_number);
        $draft['revision'] = $plan->fresh()->revision;
        $this->putJson($update, $draft)->assertUnprocessable()->assertJsonValidationErrors('returns');

        $destination = ExportMasterLocation::create(['code' => 'RETURN-EMPTY']);
        $url = route('export.fulfillment.returns.confirm', [$rd, 1]);
        $confirmation = ['returns' => [$return->id], 'destination' => 'location:'.$destination->id,
            'fingerprint' => app(ExportPalletReturnService::class)->fingerprint(collect([$return]))];
        $this->postJson($url, $confirmation)->assertUnprocessable();
        $this->post($url, $confirmation + ['placed' => 1])->assertRedirect();
        $this->assertSame($destination->id, $latest->fresh()->currentPallet->master_location_id);
        $this->assertDatabaseCount('export_pallet_returns', 0);
        $this->putJson($update, array_replace($draft, ['action' => 'confirm', 'selected' => 1]))->assertRedirect();
        $this->postJson(route('export.pallet-plans.unconfirm', [$rd, $pallet]), ['revision' => $plan->fresh()->revision])->assertRedirect();
        $this->assertSame($oldest->id, (int) ExportPalletReturn::sole()->export_stock_box_id);
        $this->assertSame($current, $oldest->fresh()->current_pallet_id);
    }

    public function test_editor_revision_allocates_an_added_rd_part_from_the_oldest_available_box(): void
    {
        $base = PartSetting::create(['part_number' => 'P-REV-BASE', 'qty_box' => 10]);
        $added = PartSetting::create(['part_number' => 'P-REV-ADD', 'qty_box' => 20]);
        $rd = $this->delivery('RD-REV-PART', [[$base->id => 1], [$added->id => 1]]);
        [$first, $second] = $rd->palletPlan->pallets;
        $plan = $rd->palletPlan;
        $this->post(route('export.pallet-plans.unconfirm', [$rd, $second]), ['revision' => $plan->revision])->assertRedirect();
        $this->post(route('export.pallet-plans.revise', [$rd, $first]), ['revision' => $plan->fresh()->revision])->assertRedirect();
        $initial = $this->receive($base);
        $older = $this->receive($added);
        $newer = $this->receive($added);
        $this->stock('REV-PART-SOURCE', $initial, $older, $newer);
        $plan->refresh();
        $rows = app(ExportPalletPlanningService::class)->rows($plan);
        $rows[1]['items'] = [];
        $rows[0]['items'][] = ['part_setting_id' => $added->id, 'pcs_per_box' => 20, 'box_quantity' => 1];
        $this->putJson(route('export.pallet-plans.update', $rd), ['action' => 'confirm', 'selected' => 1,
            'revision' => $plan->revision, 'delivery_revision' => $rd->revision, 'pallets' => $rows])->assertRedirect();
        $this->assertSame($first->id, $older->fresh()->fulfillment->plannedItem->export_planned_pallet_id);
        $this->assertNull($newer->fresh()->fulfillment);
        $this->assertSame(30, $rd->fresh()->total_pcs);
    }

    public function test_migration_treats_previous_started_picking_as_active_until_return_is_confirmed(): void
    {
        $part = PartSetting::create(['part_number' => 'P-VERIFY-LEGACY', 'qty_box' => 10]);
        $rd = $this->delivery('RD-VERIFY-LEGACY', [[$part->id => 1]]);
        $pallet = $rd->palletPlan->pallets->first();
        $box = $this->receive($part);
        $this->stock('VERIFY-LEGACY-SOURCE', $box);
        $notice = $box->fresh()->fulfillment->allocation_notice_id;
        $picking = app(ExportPickingService::class);
        $picking->start($pallet->id, $notice, $picking->startFingerprint($picking->rows($pallet->id, $notice)), $this->operator);
        $migration = require database_path('migrations/2026_12_22_000004_add_export_pallet_verification_and_returns.php');
        $migration->down();
        $migration->up();

        $this->assertNotNull($box->fresh()->fulfillment->verification_token);
        $this->postJson(route('export.pallet-plans.unconfirm', [$rd, $pallet]), ['revision' => $rd->palletPlan->revision])
            ->assertUnprocessable()->assertJsonValidationErrors('picking');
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
        $this->get(route('export.pallet-plans.show', $rd))->assertOk()->assertSee('1 dari 22 pallet dikonfirmasi')
            ->assertSeeText('Cetak semua pallet')->assertDontSee('@endif', false);
        $this->get(route('export.pallet-plans.edit', [$rd, 'active' => 5]))->assertOk()
            ->assertSee('<span class="d-sm-none">Cetak semua</span>', false)
            ->assertSee('<span class="d-none d-sm-inline">Cetak semua pallet</span>', false)
            ->assertDontSee('@endif', false);
        $queueUrl = route('export.fulfillment.placement-queue', ['delivery' => $rd->id]);
        $this->get($queueUrl)->assertOk()->assertSee('Pallet 5')->assertSee('Menunggu stok')->assertDontSee('Pallet 4');

        $first = $this->receive($part);
        $this->stock('STAGED-SPARE-A', $first);
        $this->assertSame($pallet->id, $first->fresh()->fulfillment->plannedItem->export_planned_pallet_id);
        $this->get($queueUrl)->assertSee('1 box direservasi')->assertDontSee('Mulai Persiapan');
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
        $this->verify($pallet, $notice->id);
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

    public function test_receiving_reserves_partial_stock_and_waits_for_a_complete_pallet_to_start(): void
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

        $this->assertDatabaseCount('export_fulfillment_boxes', 1);
        $this->assertNotNull($first->fresh()->fulfillment);
        $this->get(route('export.fulfillment.index'))->assertOk()->assertSee(route('export.fulfillment.placement-queue'));
        $this->get(route('export.fulfillment.placement-queue'))->assertOk()
            ->assertSee($rd->plan_code)->assertSee($another->plan_code)->assertSee('1 / 2 box')
            ->assertSee('Belum ada antrean penempatan')->assertDontSee('Mulai Persiapan');
        $queueUrl = route('export.fulfillment.placement-queue', ['delivery' => $rd->id]);
        $queuePage = $this->get($queueUrl)->assertOk()
            ->assertSee('Rincian Pallet 1')->assertSee('Sudah ditempatkan')->assertSee('P-A')->assertSee('P-B');
        $beforeStock = $queuePage->viewData('entries')->sole()['pallets']->first();
        $this->assertSame(['P-A' => 1, 'P-B' => 0], $beforeStock['parts']->pluck('available', 'part_number')->all());
        $this->assertSame(0, $beforeStock['placed']);
        $this->get(route('export.receiving.index'))->assertOk()->assertSee('Antrean Penempatan ke Stok')
            ->assertViewHas('transactions', fn ($rows) => $rows->total() === 1 && $rows[0]->kind === 'legacy');

        $this->stock('STK-B', $b);
        $notice = $first->fresh()->fulfillment->allocationNotice;
        $this->assertTrue($notice->automatic_preparation);
        $this->assertNotNull($notice->acknowledged_at);
        $this->assertSame([$first->id, $b->id], $notice->boxes()->orderBy('id')->pluck('export_stock_box_id')->all());
        $this->assertNull($later->fresh()->fulfillment);
        $this->get(route('export.receiving.index'))->assertOk()->assertViewHas('transactions', fn ($rows) => $rows->isEmpty());
        $this->get($queueUrl)->assertOk()
            ->assertSee('1 antrean penempatan')->assertSee('2 / 2 box')->assertSee('0 / 1 box')
            ->assertSee('Mulai Persiapan')->assertDontSee($another->plan_code);

        $pallet = $rd->palletPlan->pallets->first();
        $picking = app(ExportPickingService::class);
        $rows = $picking->rows($pallet->id, $notice->id);
        $picking->start($pallet->id, $notice->id, $picking->startFingerprint($rows), $this->operator);
        $this->verify($pallet, $notice->id);
        $place = fn (ExportStockBox $box) => $this->postJson(route('export.receiving.place-bulk'), [
            'return_notice' => $notice->id, 'return_pallet' => $pallet->id,
            'placements_json' => json_encode([['id' => $box->id, 'revision' => $box->fresh()->revision,
                'request_token' => (string) Str::uuid()]]),
        ])->assertRedirect();

        $place($first);
        $inProgress = $this->get($queueUrl)->assertOk()->assertDontSee('Penempatan selesai')
            ->viewData('entries')->sole()['pallets']->first();
        $this->assertSame(['P-A' => 1, 'P-B' => 1], $inProgress['parts']->pluck('available', 'part_number')->all());
        $this->assertSame(['P-A' => 1, 'P-B' => 0], $inProgress['parts']->pluck('placed', 'part_number')->all());

        $place($b);
        $finished = $this->get($queueUrl)->assertOk()->assertSee('Penempatan selesai')
            ->viewData('entries')->sole()['pallets']->first();
        $this->assertSame(['P-A' => 1, 'P-B' => 1], $finished['parts']->pluck('placed', 'part_number')->all());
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
        $this->postJson($scanUrl, $boxToScan + ['verification_token' => $this->verify($pallet, $notice->id)])
            ->assertOk()->assertJsonPath('success', true);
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
        $this->verify($pallet, $notice->id);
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

    public function test_not_full_approval_allows_automatic_fifo_to_prepare_the_remaining_full_box(): void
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
        $this->assertDatabaseCount('export_not_full_requests', 0);
        $warehouse = User::factory()->create(['role' => 'admin_warehouse']);
        $service = app(ExportNotFullService::class);
        $second = $this->receive($part);
        $this->stock('SPLIT-STOCK-B', $second);
        $request = $service->submit([
            'delivery_id' => $delivery->id, 'pallet_id' => $delivery->palletPlan->pallets()->sole()->id,
            'part_number' => $part->part_number, 'pcs_quantity' => 20, 'box_number' => '90000001',
            'request_type' => 'supplement', 'notes' => 'Box sudah dikemas 20 PCS',
        ], $warehouse);
        $this->assertDatabaseCount('export_fulfillment_boxes', 1);
        $service->approve($request->id, ['revision' => 1, 'physical_confirmed' => 1], User::factory()->create(['role' => 'supervisi']));
        $this->assertNotNull($first->fresh()->fulfillment);
        $this->assertNull($second->fresh()->fulfillment);
        $this->assertSame(80, $first->fresh()->pcs_quantity);
        $this->assertSame(80, $second->fresh()->pcs_quantity);
        $this->assertNotNull($request->fresh()->stockBox->fulfillment->placed_at);
    }
}
