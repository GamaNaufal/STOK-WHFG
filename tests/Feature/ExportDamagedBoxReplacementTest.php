<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ExportCustomer;
use App\Models\ExportCustomerStockException;
use App\Models\ExportDamagedBoxReplacement;
use App\Models\ExportDeliveryPlan;
use App\Models\ExportMasterLocation;
use App\Models\ExportPlannedPallet;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\PartSetting;
use App\Models\User;
use App\Services\ExportCustomerService;
use App\Services\ExportDamagedBoxService;
use App\Services\ExportDeliveryPlanService;
use App\Services\ExportFulfillmentCompletionService;
use App\Services\ExportPalletPlanningService;
use App\Services\ExportPickingService;
use App\Services\ExportStockAllocationNoticeService;
use App\Services\ExportStockReceivingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsExistingExportStock;
use Tests\TestCase;

class ExportDamagedBoxReplacementTest extends TestCase
{
    use RefreshDatabase, SeedsExistingExportStock;

    private User $admin;
    private PartSetting $part;
    private ExportCustomer $alpha;
    private ExportCustomer $beta;
    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
        $this->part = PartSetting::create(['part_number' => 'BRACKET-10', 'qty_box' => 10]);
        $customers = app(ExportCustomerService::class);
        $this->alpha = $customers->save(['code' => 'ALPHA', 'name' => 'PT Alpha', 'is_active' => true], $this->admin);
        $this->beta = $customers->save(['code' => 'BETA', 'name' => 'PT Beta', 'is_active' => true], $this->admin);
    }

    private function plan(int $palletCount, ?ExportCustomer $customer, bool $withCustomer = true): ExportDeliveryPlan
    {
        $delivery = app(ExportDeliveryPlanService::class)->save([
            'plan_code' => 'DEMO-EXP-0142', 'customer_id' => $customer?->id,
            'customer_name' => $customer?->name ?? 'Customer di luar master', 'source_type' => 'manual',
            'delivery_deadline' => now()->addDay()->toDateString(),
            'reserve_customer_stock' => $withCustomer, 'reserve_general_stock' => true,
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => $palletCount * 10]],
        ], $this->admin);
        $pallets = [];
        for ($position = 1; $position <= $palletCount; $position++) {
            $pallets[] = ['master_location_id' => ExportMasterLocation::create(['code' => 'DEMO-A'.$position])->id,
                'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => 1]]];
        }
        $plan = app(ExportPalletPlanningService::class)->save($delivery->id, [
            'revision' => 0, 'delivery_revision' => 1, 'action' => 'finalize', 'pallets' => $pallets,
        ], $this->admin);
        $notice = ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)->sole();
        app(ExportStockAllocationNoticeService::class)->acknowledge($delivery->id, $notice->id, $plan->revision, $this->admin);

        return $delivery->fresh(['palletPlan.pallets']);
    }

    private function receive(?ExportCustomer $owner, int $age, bool $spare = false): ExportStockBox
    {
        $number = sprintf('00840%03d', ++$this->number);
        $box = app(ExportStockReceivingService::class)->receive([
            'box_number' => $number, 'part_number' => $this->part->part_number, 'customer_id' => $owner?->id,
            'receive_token' => Str::uuid()->toString(),
        ], $this->admin, receivedAt: now()->subDays($age));
        if ($spare) {
            $this->assertNull($box->fulfillment);
            $this->storeExistingExportBoxes(collect([$box]), $this->admin, ExportMasterLocation::create(['code' => 'SRC-'.$number]));
        }

        return $box->fresh();
    }

    private function placeAndReady(ExportStockBox $box, ExportPlannedPallet $pallet): void
    {
        $commitment = $box->fresh()->fulfillment;
        if ($commitment->allocation_notice_id && $box->fresh()->current_pallet_id) {
            $picking = app(ExportPickingService::class);
            $rows = $picking->rows($pallet->id, $commitment->allocation_notice_id, recommendationsOnly: true);
            $picking->start($pallet->id, $commitment->allocation_notice_id, $picking->startFingerprint($rows), $this->admin);
        }
        app(ExportStockReceivingService::class)->place($box->id, [
            'revision' => $box->fresh()->revision, 'request_token' => Str::uuid()->toString(),
        ], $this->admin);
        $pallet->refresh()->loadMissing('palletPlan');
        app(ExportFulfillmentCompletionService::class)->ready($pallet->palletPlan->export_delivery_plan_id, $pallet->id, [
            'revision' => $pallet->palletPlan->fresh()->revision, 'fulfillment_revision' => $pallet->fulfillment_revision,
            'request_token' => Str::uuid()->toString(), 'location_id' => $pallet->master_location_id, 'placement_confirmed' => true,
        ], $this->admin);
    }

    private function removalData(ExportStockBox $box): array
    {
        return [
            'revision' => $box->fresh()->revision,
            'reason' => 'Jatuh saat pemindahan, kemasan cacat.', 'physically_removed' => true, 'confirmed' => true,
        ];
    }

    private function pick(ExportDamagedBoxReplacement $replacement, ExportStockBox $box, string $mode, ?string $reason = null): array
    {
        $pallet = $replacement->item->pallet->fresh();

        return [
            'mode' => $mode, 'candidate' => $box->id.':'.$box->fresh()->revision,
            'plan_revision' => $pallet->palletPlan->revision, 'pallet_revision' => $pallet->fulfillment_revision,
            'reason' => $reason,
        ];
    }

    public function test_ready_pallet_loses_only_its_damaged_box_and_manual_can_choose_another_owner_with_a_reason(): void
    {
        $delivery = $this->plan(2, $this->alpha);
        [$first, $second] = $delivery->palletPlan->pallets->all();
        $otherBox = $this->receive($this->alpha, 8);
        $this->placeAndReady($otherBox, $first);
        $damaged = $this->receive($this->alpha, 7);
        $this->placeAndReady($damaged, $second);
        $physical = $damaged->fresh()->currentPallet;
        $firstReadyAt = $first->fresh()->ready_at;
        $this->get(route('export.stock.box-manage', $damaged))->assertOk()
            ->assertSee('Edit data box')->assertSee('box-delete-title')
            ->assertSee(route('export.stock.box-delete', $damaged), false)
            ->assertDontSee('Hapus Box Rusak')->assertDontSee('Pilih Box Pengganti');

        $removed = $this->delete(route('export.stock.box-delete', $damaged), $this->removalData($damaged));
        $replacement = ExportDamagedBoxReplacement::sole();
        $removed->assertRedirect(route('export.stock.damaged-replacement', $replacement));
        $this->assertSoftDeleted($damaged);
        $this->assertSame($firstReadyAt->toDateTimeString(), $first->fresh()->ready_at->toDateTimeString());
        $this->assertNull($second->fresh()->ready_at);
        $this->assertNotSoftDeleted($otherBox);
        $this->assertNotNull($physical->fresh()->retired_at);
        $this->assertFalse($second->location()->firstOrFail()->is_occupied);
        $this->assertDatabaseHas('export_pallet_location_reservations', ['export_planned_pallet_id' => $second->id]);
        $this->assertSame(2, $delivery->fresh()->total_boxes);
        $this->get(route('export.fulfillment.show', $delivery))->assertOk()->assertSee('Menunggu Box Pengganti');

        $manual = $this->receive($this->beta, 35, true);
        $this->receive(null, 25, true);
        $fifo = $this->receive($this->alpha, 15, true);
        $this->receive($this->alpha, 4, true);
        $this->get(route('export.stock.damaged-replacement', $replacement))->assertOk()
            ->assertSee('Box Customer lebih dulu, lalu Box Umum')->assertSee('PT Beta')->assertSee('Umum');
        $this->assertSame($fifo->id, app(ExportDamagedBoxService::class)->fifo($replacement->item, $delivery)->id);
        $url = route('export.stock.damaged-assign', $replacement);
        $this->postJson($url, $this->pick($replacement, $manual, 'manual'))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($url, $this->pick($replacement, $manual, 'manual', 'Persetujuan penggunaan stok PT Beta.'))->assertRedirect();
        $this->assertSame($manual->id, $replacement->fresh()->replacement_box_id);
        $this->assertSame($this->beta->id, $manual->fresh()->customerReservation->export_customer_id);
        $this->assertSame($manual->fresh()->fulfillment->id, ExportCustomerStockException::sole()->fulfillment_id);
        $this->assertNull($second->fresh()->ready_at);
        $this->placeAndReady($manual, $second);
        $this->assertNotNull($second->fresh()->ready_at);
        $this->assertSame($firstReadyAt->toDateTimeString(), $first->fresh()->ready_at->toDateTimeString());
        $this->assertDatabaseHas('audit_logs', ['action' => 'damage_replaced', 'model_id' => $manual->id, 'user_id' => $this->admin->id]);
        $this->assertSame('Jatuh saat pemindahan, kemasan cacat.', AuditLog::where('action', 'deleted')
            ->where('model', 'ExportStockBox')->where('model_id', $damaged->id)->sole()->getNewValuesArray()['reason']);
    }

    public function test_fifo_matches_saved_general_rule_and_rejects_a_manually_supplied_candidate(): void
    {
        $delivery = $this->plan(1, $this->alpha, false);
        $damaged = $this->receive(null, 3);
        $this->delete(route('export.stock.box-delete', $damaged), $this->removalData($damaged))->assertRedirect();
        $replacement = ExportDamagedBoxReplacement::sole();
        $customer = $this->receive($this->alpha, 30, true);
        $general = $this->receive(null, 15, true);
        $this->receive(null, 5, true);
        $url = route('export.stock.damaged-assign', $replacement);
        $this->postJson($url, $this->pick($replacement, $customer, 'fifo'))->assertUnprocessable();
        $this->post($url, $this->pick($replacement, $general, 'fifo'))->assertRedirect();
        $this->assertSame($general->id, $replacement->fresh()->replacement_box_id);
        $this->assertTrue($general->fresh()->fulfillment->automatic_general_stock);
        $this->assertDatabaseCount('export_customer_stock_exceptions', 0);
    }

    public function test_stale_removal_and_unauthorized_removal_leave_the_reserved_box_in_place(): void
    {
        $this->plan(1, null, false);
        $damaged = $this->receive(null, 3);
        $url = route('export.stock.box-delete', $damaged);
        $data = $this->removalData($damaged);
        $withoutPhysicalConfirmation = $data;
        unset($withoutPhysicalConfirmation['physically_removed']);
        $this->deleteJson($url, $withoutPhysicalConfirmation)->assertUnprocessable()->assertJsonValidationErrors('physically_removed');
        $damaged->increment('revision');
        $this->deleteJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $damaged->fulfillment->update(['picking_started_at' => now()]);
        $data = $this->removalData($damaged);
        $this->actingAs(User::factory()->create(['role' => 'export_operator']));
        $this->deleteJson($url, $data)->assertForbidden();
        $this->assertNotSoftDeleted($damaged);
        $this->assertDatabaseCount('export_damaged_box_replacements', 0);
        $this->actingAs($this->admin);
        $this->delete($url, $data)->assertRedirect();
        $this->assertSoftDeleted($damaged);
    }

    public function test_unallocated_stock_uses_the_same_delete_form_and_redirects_to_history(): void
    {
        $free = $this->receive($this->alpha, 2, true);
        $this->get(route('export.stock.box-manage', $free))->assertOk()
            ->assertSee('Edit data box')->assertSee('box-delete-title')
            ->assertSee(route('export.stock.box-delete', $free), false)
            ->assertDontSee('Hapus Box Rusak')->assertDontSee('Pilih Box Pengganti');

        $this->delete(route('export.stock.box-delete', $free), $this->removalData($free))
            ->assertRedirect(route('export.stock.box-history', ['box_number' => $free->box_number]));
        $this->assertSoftDeleted($free);
        $this->assertDatabaseCount('export_damaged_box_replacements', 0);
    }
}
