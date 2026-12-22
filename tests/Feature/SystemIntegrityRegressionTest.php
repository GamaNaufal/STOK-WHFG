<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\DeliveryPickSession;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockInput;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\ExpiredBoxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SystemIntegrityRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_withdrawal_cannot_fulfill_an_order_during_picking_even_with_spare_stock(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $part = 'P-LOCK-01';
        PartSetting::create(['part_number' => $part, 'qty_box' => 10]);
        $order = DeliveryOrder::create([
            'sales_user_id' => $operator->id, 'customer_name' => 'Picking',
            'delivery_date' => now()->addDay(), 'status' => 'approved',
        ]);
        $item = $order->items()->create(['part_number' => $part, 'quantity' => 10]);
        [, $picked] = $this->createStoredBox($operator, $part, 10, '92110101', 'LOCK-01');
        $picked->update(['assigned_delivery_order_id' => $order->id]);
        [, $spare] = $this->createStoredBox($operator, $part, 10, '92110102', 'LOCK-02');

        $this->actingAs($operator);
        $session = $this->postJson(route('delivery.pick.start', $order))->assertOk()->json('session_id');
        $this->postJson(route('delivery.pick.scan.submit', $session), ['box_number' => $picked->box_number])
            ->assertOk()->assertJsonPath('success', true);

        $payload = ['part_number' => $part, 'pcs_quantity' => 10, 'delivery_order_item_id' => $item->id];
        $this->postJson('/delivery-stock/confirm-withdrawal', $payload)->assertStatus(405);
        DeliveryPickSession::whereKey($session)->update(['status' => 'blocked']);
        $this->postJson('/delivery-stock/confirm-withdrawal', $payload + ['delivery_order_id' => $order->id])
            ->assertStatus(405);
        $this->postJson(route('delivery.pick.complete', $session))->assertStatus(423);
        $this->assertSame(0, (int) $item->fresh()->fulfilled_quantity);
        $this->assertFalse($spare->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', 0);

        DeliveryPickSession::whereKey($session)->update(['status' => 'scanning']);
        $this->postJson(route('delivery.pick.complete', $session))->assertOk()->assertJsonPath('success', true);
        $this->assertTrue($picked->fresh()->is_withdrawn);
        $this->assertFalse($spare->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', 1);
    }

    public function test_picklist_skips_similar_reserved_and_older_fifo_part_numbers(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $part = 'Exact-A';
        PartSetting::create(['part_number' => $part, 'qty_box' => 10]);
        $order = DeliveryOrder::create([
            'sales_user_id' => $operator->id, 'customer_name' => 'Exact part',
            'delivery_date' => now()->addDay(), 'status' => 'approved',
        ]);
        $order->items()->create(['part_number' => $part, 'quantity' => 10]);
        [, $reserved] = $this->createStoredBox($operator, 'EXACT-A', 10, '92110103', 'PART-01');
        $reserved->update(['assigned_delivery_order_id' => $order->id]);
        [, $older] = $this->createStoredBox($operator, 'Exact-A ', 10, '92110104', 'PART-02');
        $older->update(['created_at' => now()->subDay()]);

        $this->actingAs($operator);
        $this->postJson(route('delivery.pick.start-verification', $order))->assertStatus(422);
        $this->assertDatabaseCount('delivery_pick_sessions', 0);
        [, $exact] = $this->createStoredBox($operator, $part, 10, '92110105', 'PART-03');
        $session = $this->postJson(route('delivery.pick.start', $order))->assertOk()->json('session_id');
        $this->assertSame($exact->id, DeliveryPickSession::findOrFail($session)->items()->sole()->box_id);
    }

    public static function obsoletePicklistReasons(): array
    {
        return [
            'missing part' => ['Other', 0, 'tidak ada'],
            'already fulfilled' => ['P-OLD', 10, '0 PCS'],
        ];
    }

    #[DataProvider('obsoletePicklistReasons')]
    public function test_obsolete_picklist_identifies_the_part_and_preserves_scans(string $currentPart, int $fulfilled, string $reason): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $order = DeliveryOrder::create([
            'sales_user_id' => $operator->id, 'customer_name' => 'Existing session',
            'delivery_date' => now()->addDay(), 'status' => 'approved',
        ]);
        $item = $order->items()->create(['part_number' => 'P-OLD', 'quantity' => 10]);
        [, $box] = $this->createStoredBox($operator, 'P-OLD', 10, '92110106', 'OLD-01');
        $this->actingAs($operator);
        $session = $this->postJson(route('delivery.pick.start', $order))->assertOk()->json('session_id');
        $this->postJson(route('delivery.pick.scan.submit', $session), ['box_number' => $box->box_number])->assertOk();
        $item->update(['part_number' => $currentPart, 'fulfilled_quantity' => $fulfilled]);

        $response = $this->postJson(route('delivery.pick.complete', $session))->assertStatus(409);
        $this->assertStringContainsString('P-OLD', $response->json('message'));
        $this->assertStringContainsString($reason, $response->json('message'));
        $this->assertDatabaseHas('delivery_pick_items', ['pick_session_id' => $session, 'status' => 'scanned']);
        $this->assertFalse($box->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', 0);
    }

    public static function invalidCompletionStates(): array
    {
        return [
            'pending approval' => ['pending', 'scanning', 'scanned', 409],
            'rejected' => ['rejected', 'scanning', 'scanned', 409],
            'correction' => ['correction', 'scanning', 'scanned', 409],
            'closed' => ['completed', 'scanning', 'scanned', 409],
            'archived' => [null, 'scanning', 'scanned', 409],
            'inactive session' => ['approved', 'approved', 'scanned', 409],
            'verification only' => ['approved', 'scanning', 'verified', 422],
            'failed scan' => ['approved', 'scanning', 'failed', 422],
            'empty picklist' => ['approved', 'scanning', null, 422],
        ];
    }

    #[DataProvider('invalidCompletionStates')]
    public function test_completion_rechecks_order_session_and_final_scan(
        ?string $orderStatus, string $sessionStatus, ?string $scanStatus, int $expectedStatus
    ): void {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        PartSetting::create(['part_number' => 'SEC-APPROVAL', 'qty_box' => 10]);
        [, $box] = $this->createStoredBox($operator, 'SEC-APPROVAL', 10, '92110001', 'SEC-LOC');
        $order = DeliveryOrder::create(['sales_user_id' => $operator->id, 'customer_name' => 'Approval',
            'delivery_date' => now()->addDay(), 'status' => 'approved']);
        $item = $order->items()->create(['part_number' => 'SEC-APPROVAL', 'quantity' => 10, 'fulfilled_quantity' => 0]);

        $this->actingAs($operator);
        $sessionId = $this->postJson(route('delivery.pick.start', $order))->assertOk()->json('session_id');
        $session = DeliveryPickSession::findOrFail($sessionId);
        if ($scanStatus === 'scanned') {
            $this->postJson(route('delivery.pick.scan.submit', $session), ['box_number' => $box->box_number])
                ->assertOk()->assertJsonPath('success', true);
        } elseif ($scanStatus === null) {
            $session->items()->delete();
        } else {
            $session->items()->update(['status' => $scanStatus]);
        }
        $session->update(['status' => $sessionStatus]);
        if ($orderStatus === null) {
            $order->delete();
        } else {
            $order->update(['status' => $orderStatus]);
        }

        $this->postJson(route('delivery.pick.complete', $session))
            ->assertStatus($expectedStatus)->assertJsonPath('success', false);
        $this->assertSame(0, (int) $item->fresh()->fulfilled_quantity);
        $this->assertSame($sessionStatus, $session->fresh()->status);
        $this->assertSame($orderStatus, DeliveryOrder::find($order->id)?->status);
        $this->assertFalse($box->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', 0);
    }

    public function test_split_cannot_remove_a_pending_not_full_hold(): void
    {
        $actor = User::factory()->create(['role' => 'admin_warehouse']);
        PartSetting::create(['part_number' => 'SEC-SPLIT', 'qty_box' => 80]);
        $order = DeliveryOrder::create(['sales_user_id' => $actor->id, 'customer_name' => 'Dummy split hold',
            'delivery_date' => now()->addDay(), 'status' => 'approved']);
        $item = DeliveryOrderItem::create(['delivery_order_id' => $order->id, 'part_number' => 'SEC-SPLIT', 'quantity' => 160]);
        $hold = \App\Models\NotFullBoxRequest::create(['box_number' => '92110002', 'part_number' => 'SEC-SPLIT',
            'pcs_quantity' => 40, 'fixed_qty' => 80, 'reason' => 'Dummy pending approval', 'request_type' => 'additional',
            'delivery_order_id' => $order->id, 'requested_by' => $actor->id, 'status' => 'pending']);
        $this->actingAs($actor)->post(route('delivery.split', $order->id), [
            'items' => [['part_number' => 'SEC-SPLIT', 'quantity' => 80]],
        ])->assertSessionHas('error');
        $this->assertSame(160, (int) $item->fresh()->quantity);
        $this->assertSame('approved', $order->fresh()->status);
        $this->assertSame('pending', $hold->fresh()->status);
        $this->assertSame(0, DeliveryOrder::where('parent_delivery_order_id', $order->id)->count());
    }

    public function test_demo_seeders_in_production_preserve_existing_users_and_create_none(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $before = $actor->fresh()->getAttributes();
        $this->app->instance('env', 'production');
        try {
            (new \Database\Seeders\UserSeeder)->run();
            (new \Database\Seeders\ExportOperatorSeeder)->run();
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($before, $actor->fresh()->getAttributes());
    }

    public function test_sales_cannot_execute_stock_withdrawal(): void
    {
        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->postJson(route('delivery.pick.complete', 1))->assertForbidden();
        $this->assertDatabaseCount('stock_withdrawals', 0);
    }

    public function test_picking_cannot_start_when_exact_quantity_cannot_be_fulfilled(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $sales = User::factory()->create(['role' => 'sales']);
        PartSetting::create(['part_number' => 'P-EXACT-01', 'qty_box' => 100]);

        [$pallet, $box] = $this->createStoredBox($operator, 'P-EXACT-01', 60, '92000001', 'LOC-EXACT-1');

        $order = DeliveryOrder::create([
            'sales_user_id' => $sales->id,
            'customer_name' => 'Exact Quantity Customer',
            'delivery_date' => now()->addDay()->toDateString(),
            'status' => 'approved',
        ]);
        $item = DeliveryOrderItem::create([
            'delivery_order_id' => $order->id,
            'part_number' => 'P-EXACT-01',
            'quantity' => 100,
            'fulfilled_quantity' => 0,
        ]);

        $this->actingAs($operator)->postJson(route('delivery.pick.start', $order))->assertStatus(422);
        $this->assertDatabaseCount('delivery_pick_sessions', 0);
        $this->assertDatabaseCount('stock_withdrawals', 0);
        $this->assertDatabaseHas('boxes', ['id' => $box->id, 'is_withdrawn' => 0]);
        $this->assertDatabaseHas('delivery_order_items', ['id' => $item->id, 'fulfilled_quantity' => 0]);
        $this->assertDatabaseHas('pallets', ['id' => $pallet->id, 'deleted_at' => null]);
    }

    public function test_approved_order_requires_final_scan_and_completion_withdraws_exactly_once(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $sales = User::factory()->create(['role' => 'sales']);
        PartSetting::create(['part_number' => 'P-ACTUAL-01', 'qty_box' => 60]);

        [, $box] = $this->createStoredBox($operator, 'P-ACTUAL-01', 60, '92000002', 'LOC-ACTUAL-1');

        $order = DeliveryOrder::create([
            'sales_user_id' => $sales->id,
            'customer_name' => 'Actual Quantity Customer',
            'delivery_date' => now()->addDay()->toDateString(),
            'status' => 'approved',
        ]);
        $item = DeliveryOrderItem::create([
            'delivery_order_id' => $order->id,
            'part_number' => 'P-ACTUAL-01',
            'quantity' => 60,
            'fulfilled_quantity' => 0,
        ]);

        $this->actingAs($operator);
        $this->get(route('delivery.fulfill', $order))->assertOk()
            ->assertSee('Gunakan sistem pengambilan')->assertDontSee('withdrawModal')->assertDontSee('confirm-withdrawal');
        $this->assertFalse(Route::has('stock-withdrawal.confirm'));
        $this->postJson('/delivery-stock/confirm-withdrawal', [
            'part_number' => 'P-ACTUAL-01',
            'pcs_quantity' => 60,
            'delivery_order_id' => $order->id,
            'delivery_order_item_id' => $item->id,
        ])->assertStatus(405);
        $this->assertFalse($box->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', 0);

        $session = $this->postJson(route('delivery.pick.start', $order))->assertOk()->json('session_id');
        $this->postJson(route('delivery.pick.complete', $session))->assertStatus(422);
        $this->postJson(route('delivery.pick.scan.submit', $session), ['box_number' => $box->box_number])->assertOk();
        $this->assertFalse($box->fresh()->is_withdrawn);
        $this->assertSame(0, (int) $item->fresh()->fulfilled_quantity);
        $this->assertDatabaseCount('stock_withdrawals', 0);

        $this->postJson(route('delivery.pick.complete', $session))->assertOk()->assertJsonPath('success', true);
        $this->postJson(route('delivery.pick.complete', $session))->assertOk()->assertJsonPath('success', true);
        $this->assertTrue($box->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', 1);
        $this->assertDatabaseHas('audit_logs', ['type' => 'stock_withdrawal', 'action' => 'completed',
            'model' => 'DeliveryPickSession', 'model_id' => $session, 'user_id' => $operator->id]);
        $this->assertDatabaseHas('stock_withdrawals', [
            'pick_session_id' => $session,
            'box_id' => $box->id,
            'pcs_quantity' => 60,
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('delivery_order_items', [
            'id' => $item->id,
            'fulfilled_quantity' => 60,
        ]);
        $this->assertDatabaseHas('delivery_orders', [
            'id' => $order->id,
            'status' => 'completed',
        ]);
    }

    public function test_split_restore_returns_all_child_parts_to_parent(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sales = User::factory()->create(['role' => 'sales']);
        $order = DeliveryOrder::create([
            'sales_user_id' => $sales->id,
            'customer_name' => 'Multi Part Split',
            'delivery_date' => now()->addDay()->toDateString(),
            'status' => 'approved',
        ]);
        DeliveryOrderItem::create([
            'delivery_order_id' => $order->id,
            'part_number' => 'P-SPLIT-A',
            'quantity' => 100,
        ]);
        DeliveryOrderItem::create([
            'delivery_order_id' => $order->id,
            'part_number' => 'P-SPLIT-B',
            'quantity' => 80,
        ]);

        $this->actingAs($admin)->post(route('delivery.split', $order->id), [
            'items' => [
                ['part_number' => 'P-SPLIT-A', 'quantity' => 40],
                ['part_number' => 'P-SPLIT-B', 'quantity' => 30],
            ],
        ])->assertSessionHas('success');

        $child = DeliveryOrder::where('parent_delivery_order_id', $order->id)->firstOrFail();

        $this->actingAs($admin)
            ->post(route('delivery.restore-split', $child->id))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('delivery_order_items', [
            'delivery_order_id' => $order->id,
            'part_number' => 'P-SPLIT-A',
            'quantity' => 100,
        ]);
        $this->assertDatabaseHas('delivery_order_items', [
            'delivery_order_id' => $order->id,
            'part_number' => 'P-SPLIT-B',
            'quantity' => 80,
        ]);
    }

    public function test_split_rejects_duplicate_part_total_above_parent_quantity(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sales = User::factory()->create(['role' => 'sales']);
        $order = DeliveryOrder::create([
            'sales_user_id' => $sales->id,
            'customer_name' => 'Duplicate Split',
            'delivery_date' => now()->addDay()->toDateString(),
            'status' => 'approved',
        ]);
        DeliveryOrderItem::create([
            'delivery_order_id' => $order->id,
            'part_number' => 'P-DUPLICATE',
            'quantity' => 100,
        ]);

        $response = $this->actingAs($admin)->post(route('delivery.split', $order->id), [
            'items' => [
                ['part_number' => 'P-DUPLICATE', 'quantity' => 60],
                ['part_number' => 'P-DUPLICATE', 'quantity' => 60],
            ],
        ]);

        $response->assertSessionHasErrors([
            'items.0.part_number',
            'items.1.part_number',
        ]);
        $this->assertDatabaseHas('delivery_order_items', [
            'delivery_order_id' => $order->id,
            'part_number' => 'P-DUPLICATE',
            'quantity' => 100,
        ]);
        $this->assertDatabaseMissing('delivery_orders', [
            'parent_delivery_order_id' => $order->id,
        ]);
    }

    public function test_expired_status_uses_box_stock_input_mapping_and_deduplicates_shared_box(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $pallet = Pallet::create(['pallet_number' => 'PLT-EXP-OLD']);
        StockLocation::create([
            'pallet_id' => $pallet->id,
            'warehouse_location' => 'EXP-OLD',
            'stored_at' => now()->subMonths(13),
        ]);

        $oldBox = $this->createBox($operator, 'P-EXP', 100, '92000003', now()->subMonths(13));
        $newBox = $this->createBox($operator, 'P-EXP', 100, '92000004', now());
        $pallet->boxes()->attach([$oldBox->id, $newBox->id]);

        $oldInput = StockInput::create([
            'pallet_id' => $pallet->id,
            'user_id' => $operator->id,
            'warehouse_location' => 'EXP-OLD',
            'pcs_quantity' => 100,
            'box_quantity' => 1,
            'stored_at' => now()->subMonths(13),
            'part_numbers' => ['P-EXP'],
        ]);
        $newInput = StockInput::create([
            'pallet_id' => $pallet->id,
            'user_id' => $operator->id,
            'warehouse_location' => 'EXP-OLD',
            'pcs_quantity' => 100,
            'box_quantity' => 1,
            'stored_at' => now(),
            'part_numbers' => ['P-EXP'],
        ]);

        DB::table('stock_input_boxes')->insert([
            [
                'stock_input_id' => $oldInput->id,
                'box_id' => $oldBox->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'stock_input_id' => $newInput->id,
                'box_id' => $newBox->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $secondPallet = Pallet::create(['pallet_number' => 'PLT-EXP-SHARED']);
        StockLocation::create([
            'pallet_id' => $secondPallet->id,
            'warehouse_location' => 'EXP-SHARED',
            'stored_at' => now(),
        ]);
        $secondPallet->boxes()->attach($newBox->id);

        $service = app(ExpiredBoxService::class);
        $service->syncStatuses();

        $this->assertDatabaseHas('boxes', ['id' => $oldBox->id, 'expired_status' => 'expired']);
        $this->assertDatabaseHas('boxes', ['id' => $newBox->id, 'expired_status' => 'active']);
        $this->assertSame(
            1,
            $service->getExpirableBoxesQuery()->where('boxes.id', $newBox->id)->count()
        );
    }

    public function test_deleting_pallet_archives_it_without_deleting_stock_input_history(): void
    {
        $supervisi = User::factory()->create(['role' => 'supervisi']);
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $pallet = Pallet::create(['pallet_number' => 'PLT-HISTORY']);
        $stockInput = StockInput::create([
            'pallet_id' => $pallet->id,
            'user_id' => $operator->id,
            'warehouse_location' => 'HISTORY-1',
            'pcs_quantity' => 0,
            'box_quantity' => 0,
            'stored_at' => now(),
            'part_numbers' => [],
        ]);

        $this->actingAs($supervisi)
            ->deleteJson(route('stock-view.pallet-delete', $pallet->id))
            ->assertOk();

        $this->assertSoftDeleted('pallets', ['id' => $pallet->id]);
        $this->assertDatabaseHas('stock_inputs', ['id' => $stockInput->id, 'pallet_id' => $pallet->id]);
    }

    public function test_deleting_user_deactivates_account_and_preserves_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create([
            'role' => 'warehouse_operator',
            'email' => 'inactive@example.test',
        ]);
        $pallet = Pallet::create(['pallet_number' => 'PLT-USER-HISTORY']);
        $stockInput = StockInput::create([
            'pallet_id' => $pallet->id,
            'user_id' => $operator->id,
            'warehouse_location' => 'USER-HISTORY',
            'pcs_quantity' => 0,
            'box_quantity' => 0,
            'stored_at' => now(),
            'part_numbers' => [],
        ]);

        $this->actingAs($admin)
            ->delete(route('users.destroy', $operator))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $operator->id, 'is_active' => 0]);
        $this->assertDatabaseHas('stock_inputs', ['id' => $stockInput->id, 'user_id' => $operator->id]);

        $this->actingAs($operator->fresh())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        auth()->logout();
        $this->flushSession();

        $this->post(route('login'), [
            'email' => 'inactive@example.test',
            'password' => 'password',
        ])->assertSessionHasErrors('email');
    }

    public function test_unused_location_routes_are_not_registered(): void
    {
        $this->assertFalse(Route::has('locations.show'));
        $this->assertFalse(Route::has('locations.create'));
    }

    public function test_partial_withdrawal_session_column_is_removed(): void
    {
        $this->assertFalse(Schema::hasColumn('delivery_pick_sessions', 'allow_partial'));
    }

    private function createStoredBox(
        User $operator,
        string $partNumber,
        int $pcs,
        string $boxNumber,
        string $location
    ): array {
        $pallet = Pallet::create(['pallet_number' => 'PLT-' . $boxNumber]);
        StockLocation::create([
            'pallet_id' => $pallet->id,
            'warehouse_location' => $location,
            'stored_at' => now(),
        ]);
        $box = $this->createBox($operator, $partNumber, $pcs, $boxNumber, now());
        $pallet->boxes()->attach($box->id);
        PalletItem::create([
            'pallet_id' => $pallet->id,
            'part_number' => $partNumber,
            'box_quantity' => 1,
            'pcs_quantity' => $pcs,
        ]);

        return [$pallet, $box];
    }

    private function createBox(
        User $operator,
        string $partNumber,
        int $pcs,
        string $boxNumber,
        $createdAt
    ): Box {
        return Box::create([
            'box_number' => $boxNumber,
            'part_number' => $partNumber,
            'pcs_quantity' => $pcs,
            'qty_box' => $pcs,
            'qr_code' => "{$boxNumber}|{$partNumber}|{$pcs}",
            'user_id' => $operator->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
