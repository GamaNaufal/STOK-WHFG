<?php

namespace Tests\Feature;

use App\Models\{ExportCustomer, ExportDeliveryPlan, ExportFulfillmentBox, ExportMasterLocation, ExportStockBox, PartSetting, User};
use App\Services\{ExportCustomerService, ExportDeliveryPlanService, ExportFulfillmentCompletionService, ExportPalletPlanningService, ExportStockAllocationNoticeService, ExportStockReceivingService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExportFlexibleDeliveryRevisionTest extends TestCase
{
    use RefreshDatabase, \Tests\Concerns\SeedsExistingExportStock;

    private User $admin;
    private PartSetting $part;
    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
        $this->part = PartSetting::create(['part_number' => 'FLEX-10', 'qty_box' => 10]);
    }

    private function plan(array $counts, ?ExportCustomer $customer = null): ExportDeliveryPlan
    {
        $delivery = app(ExportDeliveryPlanService::class)->save([
            'plan_code' => 'FLEX-REV', 'customer_name' => $customer?->name ?? 'Customer Umum', 'customer_id' => $customer?->id,
            'delivery_deadline' => now()->addWeek()->toDateString(), 'source_type' => 'manual',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => 10 * array_sum($counts)]],
        ], $this->admin);
        $plan = app(ExportPalletPlanningService::class)->save($delivery->id, [
            'revision' => 0, 'delivery_revision' => $delivery->revision, 'action' => 'finalize',
            'pallets' => array_map(fn ($count, $index) => ['master_location_id' => ExportMasterLocation::create(['code' => 'FLEX-T'.$index])->id,
                'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => $count]]], $counts, array_keys($counts)),
        ], $this->admin);
        $notice = $this->seedLegacyExportReview($plan, $this->admin);
        app(ExportStockAllocationNoticeService::class)->acknowledge($delivery->id, $notice->id, $plan->revision, $this->admin);

        return $delivery->fresh(['palletPlan.pallets']);
    }

    private function received(bool $place, ?ExportCustomer $owner = null): ExportStockBox
    {
        $receiving = app(ExportStockReceivingService::class);
        $box = $receiving->receive([
            'box_number' => sprintf('009830%02d', ++$this->number), 'part_number' => $this->part->part_number,
            'customer_id' => $owner?->id, 'receive_token' => Str::uuid()->toString(),
        ], $this->admin);
        $box = $this->seedLegacyExportCommitment($box, $this->admin);
        if ($place) {
            $box = $receiving->place($box->id, ['revision' => $box->revision, 'request_token' => Str::uuid()->toString()], $this->admin);
        }

        return $box;
    }

    private function ready(ExportDeliveryPlan $delivery, $pallet): void
    {
        $pallet->refresh();
        app(ExportFulfillmentCompletionService::class)->ready($delivery->id, $pallet->id, [
            'revision' => $delivery->palletPlan()->firstOrFail()->revision, 'fulfillment_revision' => $pallet->fulfillment_revision,
            'location_id' => $pallet->master_location_id, 'placement_confirmed' => true, 'request_token' => Str::uuid()->toString(),
        ], $this->admin);
    }

    private function revisionData(ExportDeliveryPlan $delivery, int $quantity): array
    {
        return [
            'revision' => $delivery->revision, 'request_token' => Str::uuid()->toString(),
            'plan_code' => $delivery->plan_code, 'customer_name' => $delivery->customer_name,
            'delivery_deadline' => $delivery->delivery_deadline->toDateString(), 'source_type' => 'manual',
            'revision_reason' => 'Permintaan terbaru dari customer.',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => $quantity]],
        ];
    }

    public function test_rescheduling_a_ready_pallet_keeps_its_exact_reservation_and_ready_confirmation(): void
    {
        $delivery = $this->plan([1]);
        $pallet = $delivery->palletPlan->pallets->sole();
        $box = $this->received(true);
        $this->ready($delivery, $pallet);
        $readyAt = $pallet->fresh()->ready_at->toJSON();
        $commitmentId = $box->fresh()->fulfillment->id;
        $deadline = now()->addDays(10)->toDateString();
        $url = route('export.delivery-plans.update', $delivery);
        $data = ['delivery_deadline' => $deadline] + $this->revisionData($delivery, 10);
        $this->put($url, $data)->assertRedirect(route('export.delivery-plans.show', $delivery));
        $this->put($url, $data)->assertRedirect(route('export.delivery-plans.show', $delivery));
        $this->assertSame($deadline, $delivery->fresh()->delivery_deadline->toDateString());
        $this->assertSame($commitmentId, $box->fresh()->fulfillment->id);
        $this->assertSame($readyAt, $pallet->fresh()->ready_at->toJSON());
        $this->assertTrue($delivery->fresh()->palletPlan->isFinalFor($delivery->fresh()));
        $this->assertDatabaseCount('export_delivery_revisions', 0);
        app(ExportFulfillmentCompletionService::class)->complete($delivery->id, [
            'revision' => $delivery->palletPlan()->firstOrFail()->revision, 'request_token' => Str::uuid()->toString(), 'shipped_confirmed' => 1,
        ], $this->admin);
        $this->get(route('export.delivery-plans.edit', $delivery))->assertNotFound();
        $this->putJson($url, $this->revisionData($delivery, 20))->assertNotFound();
    }

    public function test_reduction_stages_one_physical_return_and_releases_one_reservation_preserving_the_other_pallet(): void
    {
        $delivery = $this->plan([1, 3]);
        [$first, $second] = $delivery->palletPlan->pallets->all();
        $firstBox = $this->received(true);
        $this->ready($delivery, $first);
        $secondBox = $this->received(true);
        $picked = $this->received(false);
        $picked->fulfillment->update(['picking_started_at' => now()]);
        $unused = $this->received(false);
        $update = route('export.delivery-plans.update', $delivery);
        $data = $this->revisionData($delivery, 20);
        $this->put($update, $data)->assertRedirect(route('export.delivery-plans.revision', $delivery));
        $this->put($update, $data)->assertRedirect(route('export.delivery-plans.revision', $delivery));
        $revision = $delivery->pendingRevision()->sole();
        $this->putJson($update, $this->revisionData($delivery, 30))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->get(route('export.delivery-plans.index'))->assertOk()->assertSee('Menunggu Penyesuaian');
        $this->get(route('export.pallet-plans.show', $delivery))->assertOk()->assertSee('Menunggu Penyesuaian')->assertDontSee('Cetak semua pallet');
        $this->assertSame([$second->id], $revision->pallets()->pluck('export_planned_pallets.id')->all());
        $this->assertSame(40, $delivery->fresh()->total_pcs);
        $this->assertNotNull($first->fresh()->ready_at);
        $this->assertNotNull($picked->fresh()->fulfillment);
        $this->assertNotNull($unused->fresh()->fulfillment);
        $this->get(route('export.fulfillment.show', $delivery))->assertOk()->assertSee('Menunggu Penyesuaian');
        $review = $this->get(route('export.delivery-plans.revision', $delivery))->assertOk()
            ->assertSee('Wajib Pengembalian Fisik')->assertSee('Lepas Reservasi, Posisi Tetap')
            ->assertSee($picked->box_number)->assertSee($unused->box_number)->assertDontSee($firstBox->box_number);
        $fingerprint = $review->viewData('impact')['fingerprint'];
        $this->postJson(route('export.fulfillment.complete', $delivery), [
            'revision' => $delivery->palletPlan()->firstOrFail()->revision, 'request_token' => Str::uuid()->toString(), 'shipped_confirmed' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $confirm = route('export.delivery-plans.revision-apply', [$delivery, $revision]);
        $this->postJson($confirm, ['fingerprint' => $fingerprint])->assertUnprocessable()->assertJsonValidationErrors('destination');
        $returnLocation = ExportMasterLocation::create(['code' => 'FLEX-RETURN']);
        $picked->increment('revision');
        $this->postJson($confirm, ['fingerprint' => $fingerprint, 'destination' => 'location:'.$returnLocation->id, 'return_confirmed' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertNotNull($picked->fresh()->fulfillment);
        $fingerprint = $this->get(route('export.delivery-plans.revision', $delivery))->assertOk()->viewData('impact')['fingerprint'];
        $this->post($confirm, ['fingerprint' => $fingerprint, 'destination' => 'location:'.$returnLocation->id, 'return_confirmed' => 1])
            ->assertRedirect(route('export.delivery-plans.show', $delivery));
        $this->assertSame('applied', $revision->fresh()->status);
        $this->assertSame(20, $delivery->fresh()->total_pcs);
        $this->assertNull($picked->fresh()->fulfillment);
        $this->assertSame($returnLocation->id, $picked->fresh()->currentPallet->master_location_id);
        $this->assertNull($unused->fresh()->fulfillment);
        $this->assertNotNull($secondBox->fresh()->fulfillment);
        $this->assertNotNull($first->fresh()->ready_at);
        $this->ready($delivery, $second);
        $this->assertNotNull($second->fresh()->ready_at);
    }

    public function test_new_customer_releases_unpicked_stock_of_the_previous_owner_and_uses_the_new_owner_for_the_shortage(): void
    {
        $customers = app(ExportCustomerService::class);
        $alpha = $customers->save(['code' => 'FLEX-A', 'name' => 'PT Flex Alpha', 'is_active' => true], $this->admin);
        $beta = $customers->save(['code' => 'FLEX-B', 'name' => 'PT Flex Beta', 'is_active' => true], $this->admin);
        $delivery = $this->plan([1], $alpha);
        $original = $this->received(false, $alpha);
        $candidate = $this->received(false, $beta);
        $this->assertNull($candidate->fulfillment);
        $this->put(route('export.delivery-plans.update', $delivery), [
            'customer_reference_version' => 1, 'customer_id' => $beta->id, 'customer_name' => $beta->name,
        ] + $this->revisionData($delivery, 10))->assertRedirect(route('export.delivery-plans.show', $delivery));
        $this->assertSame($beta->id, $delivery->customerLink()->firstOrFail()->export_customer_id);
        $this->assertNull($original->fresh()->fulfillment);
        $this->assertNotNull(ExportFulfillmentBox::where('export_stock_box_id', $candidate->id)->first());
        $this->assertSame($beta->id, $candidate->fresh()->customerReservation->export_customer_id);
    }

    public function test_additional_demand_uses_the_selected_pallet_and_the_oldest_stock_allowed_by_the_plan(): void
    {
        $customers = app(ExportCustomerService::class);
        $owner = $customers->save(['code' => 'FLEX-A', 'name' => 'PT Flex Alpha', 'is_active' => true], $this->admin);
        $other = $customers->save(['code' => 'FLEX-B', 'name' => 'PT Flex Beta', 'is_active' => true], $this->admin);
        $delivery = $this->plan([1, 1], $owner);
        [$first, $second] = $delivery->palletPlan->pallets->all();
        $firstBox = $this->received(true, $owner);
        $this->ready($delivery, $first);
        $this->received(true, $owner);
        $this->ready($delivery, $second);
        $otherStock = $this->received(false, $other);
        $oldestAllowed = $this->received(false, $owner);
        $newestAllowed = $this->received(false, $owner);

        $this->put(route('export.delivery-plans.update', $delivery), ['additional_pallet_id' => $second->id]
            + $this->revisionData($delivery, 30))->assertRedirect(route('export.delivery-plans.show', $delivery));

        $this->assertNotNull($first->fresh()->ready_at);
        $this->assertSame($first->id, $firstBox->fresh()->fulfillment->plannedItem->export_planned_pallet_id);
        $this->assertNull($second->fresh()->ready_at);
        $this->assertSame(2, $second->items()->sole()->box_quantity);
        $this->assertNull($otherStock->fresh()->fulfillment);
        $this->assertSame($second->id, $oldestAllowed->fresh()->fulfillment->plannedItem->export_planned_pallet_id);
        $this->assertNull($newestAllowed->fresh()->fulfillment);
    }
}
