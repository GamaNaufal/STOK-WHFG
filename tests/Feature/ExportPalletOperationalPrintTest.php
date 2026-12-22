<?php

namespace Tests\Feature;

use App\Models\{AuditLog, ExportDeliveryPlan, ExportMasterLocation, ExportStockBox, PartSetting, RoleFeatureAccess, User};
use App\Services\{ExportDeliveryPlanService, ExportPalletPlanningService, ExportStockReceivingService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExportPalletOperationalPrintTest extends TestCase
{
    use RefreshDatabase, \Tests\Concerns\SeedsExistingExportStock;

    private User $operator;
    private PartSetting $part;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->operator = User::factory()->create(['role' => 'export_operator']);
        $this->actingAs($this->operator);
        $this->part = PartSetting::create(['part_number' => 'PRINT-OPS', 'qty_box' => 10]);
    }

    private function plan(): ExportDeliveryPlan
    {
        $delivery = app(ExportDeliveryPlanService::class)->save(['plan_code' => 'OPS-'.Str::random(6),
            'customer_name' => 'Customer Label', 'delivery_deadline' => '2026-12-25', 'source_type' => 'manual',
            'items' => [['part_number' => $this->part->part_number, 'pcs_quantity' => 20]]], $this->operator);
        $rows = [];
        foreach ([1, 2] as $number) {
            $location = ExportMasterLocation::create(['code' => $delivery->plan_code.'-'.$number]);
            $rows[] = ['master_location_id' => $location->id, 'items' => [['part_setting_id' => $this->part->id, 'box_quantity' => 1]]];
        }
        app(ExportPalletPlanningService::class)->save($delivery->id, ['revision' => 0, 'delivery_revision' => 1,
            'action' => 'finalize', 'pallets' => $rows], $this->operator);

        return $delivery->fresh('palletPlan.pallets');
    }

    private function receive(): ExportStockBox
    {
        return app(ExportStockReceivingService::class)->receive(['box_number' => sprintf('009850%02d', ++$this->sequence),
            'part_number' => $this->part->part_number, 'receive_token' => (string) Str::uuid()], $this->operator);
    }

    private function place(ExportStockBox $box, array $destination = []): ExportStockBox
    {
        return app(ExportStockReceivingService::class)->place($box->id,
            ['revision' => $box->revision, 'request_token' => (string) Str::uuid()] + $destination, $this->operator);
    }

    public function test_planned_label_uses_the_real_physical_identity_and_keeps_full_delivery_order(): void
    {
        $delivery = $this->plan();
        $planned = $delivery->palletPlan->pallets->first();
        $parameters = ['deliveryPlan' => $delivery->id, 'pallet' => $planned->id];
        $url = route('export.pallet-print.planned.label', $parameters);
        $this->get($url)->assertOk()->assertSee('Belum terbentuk')->assertSee('LOKASI TUJUAN')
            ->assertSee('1 OF 2')->assertSee($planned->location_code)->assertSee('25/12/2026');
        $box = $this->seedLegacyExportCommitment($this->receive(), $this->operator);
        $this->get(route('export.fulfillment.placement-legacy', $planned))->assertOk()->assertSee($url)
            ->assertSee(route('export.pallet-print.planned.details', $parameters));
        $box = $this->place($box);
        $physical = $box->currentPallet;
        $audits = AuditLog::count();
        $this->get($url)->assertOk()->assertSee($physical->number)->assertSee('LOKASI PALLET');
        $this->get(route('export.pallet-print.planned.details', $parameters))->assertOk()->assertSee($physical->number)
            ->assertSee('aria-label="1 of 2"', false)->assertDontSee('aria-label="2 of 2"', false);
        $this->get(route('export.pallet-plans.print-pallet', $parameters))->assertOk()
            ->assertSeeInOrder(['DELIVERY DATE', '25-Dec-2026', '>Pallet 1<'], false)
            ->assertDontSee($physical->number)->assertDontSee($planned->location_code);
        $this->get(route('export.fulfillment.show', $delivery))->assertOk()->assertSee($url);
        $this->assertSame($audits, AuditLog::count());
        $other = $this->plan();
        $this->get(route('export.pallet-print.planned.label', ['deliveryPlan' => $other->id, 'pallet' => $planned->id]))->assertNotFound();
    }

    public function test_spare_pallet_prints_actual_contents_and_buttons_appear_in_stock_and_receipt(): void
    {
        $box = $this->receive();
        $location = ExportMasterLocation::create(['code' => 'OPS-SPARE']);
        $box = $this->place($box, ['location_id' => $location->id]);
        $physical = $box->currentPallet;
        $parameters = ['physical' => $physical->id];
        $details = route('export.pallet-print.physical.details', $parameters);
        $label = route('export.pallet-print.physical.label', $parameters);
        $audits = AuditLog::count();
        $this->get($details)->assertOk()->assertSee($physical->number)->assertSee('PRINT-OPS')
            ->assertViewHas('boxCount', 1)->assertViewHas('totalPcs', 10);
        $this->get($label)->assertOk()->assertSee($physical->number)->assertSee('OPS-SPARE')->assertSee('Stok cadangan');
        $stockUrl = route('export.stock.pallet-boxes', ['pallet' => $physical->id, 'mode' => 'pallet']);
        $this->get($stockUrl)->assertOk()->assertSee($details)->assertSee($label);
        $html = $this->getJson($stockUrl)->assertOk()->json('html');
        $this->assertStringContainsString($details, $html);
        $this->assertStringContainsString($label, $html);
        $this->get(route('export.receiving.transactions.legacy', $box))->assertOk()->assertSee($details)->assertSee($label);
        $this->assertSame($audits, AuditLog::count());
        $physical->update(['retired_at' => now()]);
        $this->get($details)->assertNotFound();
        $this->get($label)->assertNotFound();
    }

    public function test_stock_only_and_schedule_only_roles_can_print_and_revoked_access_is_rejected(): void
    {
        $delivery = $this->plan();
        $planned = $delivery->palletPlan->pallets->first();
        $parameters = ['deliveryPlan' => $delivery->id, 'pallet' => $planned->id];
        $access = RoleFeatureAccess::create(['role' => 'export_operator', 'permissions_version' => \App\Services\GranularFeaturePermissions::VERSION,
            'permissions' => ['export_fulfillment']]);
        $this->get(route('export.pallet-print.planned.label', $parameters))->assertOk();
        $this->get(route('export.pallet-print.planned.details', $parameters))->assertOk();
        $access->update(['permissions' => ['export_stock_view']]);
        $this->get(route('export.pallet-print.planned.label', $parameters))->assertOk();
        $access->update(['permissions' => []]);
        $this->get(route('export.pallet-print.planned.label', $parameters))->assertForbidden();
        $this->get(route('export.pallet-print.planned.details', $parameters))->assertForbidden();
    }
}
