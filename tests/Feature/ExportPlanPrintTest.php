<?php

namespace Tests\Feature;

use App\Models\{AuditLog, ExportCustomer, ExportDeliveryPlan, ExportMasterLocation, PartSetting, RoleFeatureAccess, User};
use App\Services\{ExportDeliveryPlanService, ExportPalletPlanningService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportPlanPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;
    private PartSetting $a;
    private PartSetting $b;

    protected function setUp(): void
    {
        parent::setUp(); $this->withoutVite();
        $this->operator = User::factory()->create(['role' => 'export_operator']); $this->actingAs($this->operator);
        $this->a = PartSetting::create(['part_number' => 'PRINT-A','qty_box' => 20]);
        $this->b = PartSetting::create(['part_number' => 'PRINT-B','qty_box' => 50]);
    }

    private function delivery()
    {
        return app(ExportDeliveryPlanService::class)->save(['plan_code' => 'RD-PRINT-001'.(ExportDeliveryPlan::withTrashed()->count() ? '-'.(ExportDeliveryPlan::withTrashed()->count()+1) : ''),'customer_name' => 'Customer Print & Export',
            'delivery_deadline' => '2026-11-20','source_type' => 'manual','items' => [
                ['part_number' => $this->a->part_number,'pcs_quantity' => 200], ['part_number' => $this->b->part_number,'pcs_quantity' => 200],
            ]],$this->operator);
    }

    private function planning($delivery, string $action = 'finalize')
    {
        $rows = [];
        foreach ([[6,4],[4,0]] as $i => [$a,$b]) {
            $items = [['part_setting_id' => $this->a->id,'box_quantity' => $a]];
            if ($b) $items[] = ['part_setting_id' => $this->b->id,'box_quantity' => $b];
            $rows[] = ['master_location_id' => ExportMasterLocation::create(['code' => 'PRINT-'.$delivery->id.'-'.$i])->id,'items' => $items];
        }
        return app(ExportPalletPlanningService::class)->save($delivery->id,['revision' => 0,'delivery_revision' => $delivery->revision,
            'action' => $action,'pallets' => $rows],$this->operator);
    }

    public function test_final_delivery_and_pallet_prints_preserve_snapshot_and_never_mutate_inventory(): void
    {
        $delivery = $this->delivery(); $planning = $this->planning($delivery); $audits = AuditLog::count();
        $this->a->update(['qty_box' => 999]);
        $this->get(route('export.delivery-plans.show',$delivery))->assertOk()->assertSee(route('export.delivery-plans.print',$delivery));
        $this->get(route('export.pallet-plans.show',$delivery))->assertOk()->assertSee('Cetak semua pallet')->assertSee('Cetak pallet');
        $this->get(route('export.delivery-plans.print',$delivery))->assertOk()
            ->assertSeeInOrder(['Customer Print &amp; Export', 'Qty Box', 'Qty Export', 'PRINT-A', 'Delivery Date', 'PREPARED', 'MADE IN INDONESIA'], false)
            ->assertSee('RD-PRINT-001')->assertDontSee('999')->assertViewHas('addressLines', [])
            ->assertViewHas('delivery',fn ($d) => $d->total_boxes === 14 && $d->items[0]->pcs_per_box === 20);
        $response = $this->get(route('export.pallet-plans.print',$delivery))->assertOk()
            ->assertSeeInOrder(['DELIVERY DATE', '20-Nov-2026', '>Pallet 1<', 'DELIVERY DATE', '20-Nov-2026', '>Pallet 2<'], false)
            ->assertDontSee('Kode RD')->assertDontSee($delivery->plan_code)
            ->assertDontSee('Kode pallet fisik')->assertDontSee('Lokasi')->assertDontSee('Revisi')->assertDontSee('Pallet rencana')
            ->assertSee('Nomor part')->assertSee('Jumlah box')
            ->assertSee('Total PCS')->assertSee('PREPARED')->assertSee('QC OUTGOING')
            ->assertSee('Kawasan Industri Indotaisei')->assertSee('Blok K - 6, Cikampek')
            ->assertSee('Jawa Barat - Indonesia 41373')->assertSee('351216')->assertSee('351137')
            ->assertSee('class="letterhead-logo"', false)->assertDontSee('pallet-label-load')
            ->assertSee('aria-label="1 of 2"', false)->assertSee('aria-label="2 of 2"', false)
            ->assertDontSee('<form',false)->assertViewHas('pallets',fn ($p) => $p->count() === 2 && $p[0]->items->count() === 2);
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private',$response->headers->get('Cache-Control'));
        $this->assertSame($audits,AuditLog::count());
        $this->assertDatabaseCount('export_stock_boxes',0); $this->assertDatabaseCount('export_stock_movements',0);
        $this->assertSame(2,$planning->reservations()->count());
    }

    public function test_single_pallet_print_is_scoped_to_this_delivery(): void
    {
        $delivery = $this->delivery(); $planning = $this->planning($delivery); $pallet = $planning->pallets()->firstOrFail();
        $this->get(route('export.pallet-plans.print-pallet',['deliveryPlan' => $delivery->id,'pallet' => $pallet->id]))->assertOk()
            ->assertSeeInOrder(['DELIVERY DATE', '20-Nov-2026', '>Pallet 1<'], false)
            ->assertDontSee('Pallet 2')->assertViewHas('pallets',fn ($p) => $p->count() === 1 && $p[0]->id === $pallet->id);
        $second = $planning->pallets()->get()->last();
        $second->update(['position' => 4]);
        $this->get(route('export.pallet-plans.print-pallet', ['deliveryPlan' => $delivery->id, 'pallet' => $second->id]))
            ->assertOk()->assertSee('Pallet 4')->assertSee('aria-label="2 of 2"', false);
        $other = $this->delivery(); $otherPlan = $this->planning($other);
        $this->get(route('export.pallet-plans.print-pallet',['deliveryPlan' => $other->id,'pallet' => $pallet->id]))->assertNotFound();
        $this->get(route('export.pallet-plans.print-pallet',['deliveryPlan' => $delivery->id,'pallet' => 'bad']))->assertNotFound();
    }

    public function test_single_print_numbering_applies_to_both_labels_without_saving_it(): void
    {
        $delivery = $this->delivery();
        $planning = $this->planning($delivery);
        $pallet = $planning->pallets()->firstOrFail();
        $url = route('export.pallet-plans.print-pallet', [$delivery, $pallet]);

        $this->get($url.'?print_number=7&print_total=10')->assertOk()
            ->assertSee('aria-label="7 of 10"', false)
            ->assertSeeInOrder(['DELIVERY DATE', '20-Nov-2026', '>Pallet 7<'], false)
            ->assertSee('PRINT-A');
        $this->get($url.'?print_number=1&print_total=100')->assertOk()->assertSee('aria-label="1 of 100"', false);
        foreach (['print_number=11&print_total=10', 'print_number=0&print_total=10', 'print_number=7', 'print_number[]=7&print_total=10'] as $query) {
            $this->get($url.'?'.$query)->assertUnprocessable();
        }
        $this->get($url)->assertOk()->assertSee('aria-label="1 of 2"', false);
        $this->get(route('export.pallet-plans.print', [$delivery, 'print_number' => 7, 'print_total' => 10]))->assertOk()
            ->assertSee('aria-label="1 of 2"', false)->assertSee('aria-label="2 of 2"', false);
        $this->assertSame(1, $pallet->fresh()->position);
    }

    public function test_draft_prints_only_confirmed_pallets_with_totals_from_the_saved_draft(): void
    {
        $delivery = $this->delivery();
        $service = app(ExportPalletPlanningService::class);
        $rows = array_fill(0, 10, ['items' => []]);
        $rows[4] = [
            'master_location_id' => ExportMasterLocation::create(['code' => 'PRINT-5'])->id,
            'items' => [['part_setting_id' => $this->a->id, 'box_quantity' => 1]],
        ];
        $draft = $service->save($delivery->id, [
            'action' => 'confirm', 'selected' => 5, 'revision' => 0, 'delivery_revision' => $delivery->revision, 'pallets' => $rows,
        ], $this->operator);
        $confirmed = $draft->pallets()->where('position', 5)->firstOrFail();
        $unconfirmed = $draft->pallets()->firstOrFail();
        $bulk = route('export.pallet-plans.print', $delivery);
        $single = route('export.pallet-plans.print-pallet', [$delivery, $confirmed]);
        $blocked = route('export.pallet-plans.print-pallet', [$delivery, $unconfirmed]);

        $this->get($bulk)->assertOk()->assertSee('aria-label="5 of 10"', false)
            ->assertSeeInOrder(['DELIVERY DATE', '20-Nov-2026', '>Pallet 5<'], false)
            ->assertViewHas('pallets', fn ($pallets) => $pallets->modelKeys() === [$confirmed->id]);
        $this->get($single)->assertOk()->assertSee('aria-label="5 of 10"', false);
        $this->get($blocked.'?print_number=1&print_total=10')->assertConflict();
        $this->get(route('export.delivery-plans.print', $delivery))->assertConflict();
        $this->get(route('export.pallet-print.planned.details', [$delivery, $confirmed]))->assertConflict();
        $this->get(route('export.pallet-plans.show', $delivery))->assertOk()
            ->assertSee('href="'.$bulk.'"', false)->assertSee('href="'.$single.'"', false)
            ->assertSee('data-print-number="5"', false)->assertDontSee('href="'.$blocked.'"', false);
        $this->get(route('export.pallet-plans.edit', [$delivery, 'active' => 5]))->assertOk()
            ->assertSee('href="'.$bulk.'"', false)->assertSee('data-print-total="10"', false);

        $rows = $service->rows($draft);
        $rows[] = ['items' => []];
        $draft = $service->save($delivery->id, ['action' => 'draft', 'revision' => $draft->revision,
            'delivery_revision' => $delivery->revision, 'keep_positions' => true, 'pallets' => $rows], $this->operator);
        $this->get($bulk)->assertOk()->assertSee('aria-label="5 of 11"', false);
        $service->unconfirm($delivery->id, $confirmed->id, $draft->revision, $this->operator);
        $this->get($bulk)->assertConflict();
        $this->get($single)->assertConflict();
    }

    public function test_pallet_label_uses_current_master_address_and_leaves_incomplete_address_blank(): void
    {
        $delivery = $this->delivery();
        $this->planning($delivery);
        $customer = ExportCustomer::create(['code' => 'PRINT-CUSTOMER', 'name' => 'Customer Print & Export',
            'is_active' => true, 'revision' => 1, 'warehouse_address' => [
                'country' => 'US', 'line_1' => '1605 Fortune Drive', 'city' => 'Winchester',
                'region' => 'KY', 'postal_code' => '40391',
            ]]);
        $delivery->customerLink()->create(['export_customer_id' => $customer->id, 'source_name' => $customer->name]);
        $url = route('export.pallet-plans.print', $delivery);
        $this->get($url)->assertOk()->assertSee('1605 Fortune Drive')->assertSee('Winchester')
            ->assertSee('KY 40391')->assertSee('Amerika Serikat');
        $deliveryPrint = route('export.delivery-plans.print', $delivery);
        $this->get($deliveryPrint)->assertOk()->assertSeeInOrder(['1605 Fortune Drive', 'Winchester', 'KY 40391', 'Qty Export']);
        $customer->update(['warehouse_address' => ['country' => 'US', 'line_1' => 'Incomplete street']]);
        $this->get($url)->assertOk()->assertDontSee('Incomplete street')->assertViewHas('addressLines', []);
        $this->get($deliveryPrint)->assertOk()->assertDontSee('Incomplete street')->assertViewHas('addressLines', []);

        $country = 'United States of America';
        $customer->update(['warehouse_address' => [
            'country' => $country, 'text' => "1605 Fortune Drive,\n\nWinchester, KY 40391",
        ]]);
        $expected = ['1605 Fortune Drive, Winchester, KY 40391', $country];
        $this->get($url)->assertOk()->assertViewHas('addressLines', $expected)->assertSeeInOrder($expected);
        $this->get($deliveryPrint)->assertOk()->assertViewHas('addressLines', $expected)->assertSeeInOrder($expected);
    }

    public function test_print_requires_current_final_planning_and_links_disappear_after_reopening(): void
    {
        $delivery = $this->delivery();
        $urls = [route('export.delivery-plans.print',$delivery),route('export.pallet-plans.print',$delivery)];
        foreach ($urls as $url) $this->get($url)->assertStatus(409);
        $this->get(route('export.delivery-plans.show',$delivery))->assertDontSee('href="'.$urls[0].'"',false);
        $planning = $this->planning($delivery,'draft');
        foreach ($urls as $url) $this->get($url)->assertStatus(409);
        $planning->update(['status' => 'final','delivery_revision' => 999]);
        foreach ($urls as $url) $this->get($url)->assertStatus(409);
        $planning->update(['delivery_revision' => $delivery->revision]);
        foreach ($urls as $url) $this->get($url)->assertOk();
        app(ExportPalletPlanningService::class)->transition($delivery->id,$planning->revision,$this->operator);
        foreach ($urls as $url) $this->get($url)->assertStatus(409);
        $this->get(route('export.pallet-plans.show',$delivery))->assertDontSee('href="'.$urls[1].'"',false);
        $planning->refresh()->update(['status' => 'cancelled']);
        foreach ($urls as $url) $this->get($url)->assertStatus(409);
        $delivery->delete();
        foreach ($urls as $url) $this->get($url)->assertNotFound();
    }

    public function test_print_routes_keep_delivery_and_pallet_permissions_independent(): void
    {
        $delivery = $this->delivery(); $planning = $this->planning($delivery); $pallet = $planning->pallets()->firstOrFail();
        $palletUrl = route('export.pallet-plans.print-pallet',['deliveryPlan' => $delivery->id,'pallet' => $pallet->id]);
        $access = RoleFeatureAccess::create(['role' => 'export_operator','permissions' => ['export_pallet_plans']]);
        $this->get(route('export.pallet-plans.print',$delivery))->assertOk(); $this->get($palletUrl)->assertOk();
        $this->get(route('export.delivery-plans.print',$delivery))->assertForbidden();
        $this->get(route('export.pallet-plans.show',$delivery))->assertDontSee('href="'.route('export.delivery-plans.print',$delivery).'"',false);
        $access->update(['permissions' => ['export_delivery_plans']]);
        $this->get(route('export.delivery-plans.print',$delivery))->assertOk();
        $this->get(route('export.pallet-plans.print',$delivery))->assertForbidden(); $this->get($palletUrl)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'warehouse_operator']));
        $this->get(route('export.delivery-plans.print',$delivery))->assertForbidden(); $this->get($palletUrl)->assertForbidden();
    }
}
