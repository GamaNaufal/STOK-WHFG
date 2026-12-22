<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Box;
use App\Models\DeliveryOrder;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockLocation;
use App\Models\StockWithdrawal;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliveryArchiveHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
    }

    private function order(string $status = 'processing'): DeliveryOrder
    {
        $order = DeliveryOrder::create([
            'sales_user_id' => $this->admin->id,
            'customer_name' => 'PT Contoh',
            'delivery_date' => now()->addDay(),
            'status' => $status,
        ]);
        $order->items()->create(['part_number' => 'PART-A', 'quantity' => 200, 'fulfilled_quantity' => 0]);

        return $order;
    }

    private function legacyWithdrawal(int|string|null $orderId): StockWithdrawal
    {
        $withdrawal = StockWithdrawal::create([
            'withdrawal_batch_id' => (string) Str::uuid(),
            'user_id' => $this->admin->id,
            'part_number' => 'PART-A',
            'pcs_quantity' => 100,
            'box_quantity' => 1,
            'warehouse_location' => 'A01',
            'status' => 'completed',
            'withdrawn_at' => now(),
        ]);
        AuditService::record('stock_withdrawal', 'completed', 'StockWithdrawal', $withdrawal->id,
            $this->admin->id, [], [
                'delivery_order_id' => $orderId,
                'withdrawal_batch_id' => $withdrawal->withdrawal_batch_id,
                'pcs_quantity' => 100,
            ]);

        return $withdrawal;
    }

    public function test_fulfilled_line_alone_prevents_deletion_and_keeps_the_picklist_and_assignment(): void
    {
        $order = $this->order();
        $item = $order->items()->create(['part_number' => 'PART-B', 'quantity' => 200, 'fulfilled_quantity' => 100]);
        $box = Box::create([
            'box_number' => '92003001', 'part_number' => 'PART-B', 'pcs_quantity' => 100,
            'qty_box' => 100, 'qr_code' => '92003001|PART-B|100', 'user_id' => $this->admin->id,
            'assigned_delivery_order_id' => $order->id,
        ]);
        $session = $order->pickSessions()->create(['created_by' => $this->admin->id, 'status' => 'scanning', 'started_at' => now()]);
        $pick = $session->items()->create([
            'box_id' => $box->id, 'part_number' => 'PART-B', 'pcs_quantity' => 100, 'status' => 'pending',
        ]);

        $this->delete(route('delivery.destroy', $order))->assertSessionHas('error',
            "DO #{$order->id} tidak dapat dihapus karena part PART-B sudah terpenuhi 100 dari 200 PCS. Periksa riwayat pengiriman.");

        $this->assertFalse($order->fresh()->trashed());
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame(100, (int) $item->fresh()->fulfilled_quantity);
        $this->assertSame('scanning', $session->fresh()->status);
        $this->assertModelExists($pick);
        $this->assertSame($order->id, (int) $box->fresh()->assigned_delivery_order_id);
    }

    public function test_direct_withdrawal_is_protected_even_without_a_session_or_fulfilled_counter(): void
    {
        $order = $this->order();
        $withdrawal = $this->legacyWithdrawal($order->id);

        $this->delete(route('delivery.destroy', $order))->assertSessionHas('error',
            "DO #{$order->id} tidak dapat dihapus karena audit mencatat pengeluaran stok. Periksa riwayat pengiriman.");

        $this->assertFalse($order->fresh()->trashed());
        $this->assertNull($withdrawal->fresh()->pick_session_id);
        $this->assertSame('completed', $withdrawal->fresh()->status);
        $this->assertDatabaseCount('stock_withdrawals', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_other_orders_unlinked_withdrawals_and_invalid_snapshots_do_not_block_a_clean_order(): void
    {
        $order = $this->order('approved');
        $this->legacyWithdrawal($order->id.'0');
        $this->legacyWithdrawal(null);
        AuditLog::create([
            'type' => 'stock_withdrawal', 'model' => 'StockWithdrawal', 'action' => 'completed',
            'new_values' => '{broken', 'user_id' => $this->admin->id,
        ]);

        $this->delete(route('delivery.destroy', $order))->assertSessionHas('success');

        $this->assertSoftDeleted($order);
        $this->assertDatabaseCount('stock_withdrawals', 2);
    }

    public static function childHistory(): array
    {
        return ['fulfilled quantity' => [true], 'legacy audit with string ID' => [false]];
    }

    #[DataProvider('childHistory')]
    public function test_restore_cannot_archive_a_child_with_shipment_history(bool $fulfilled): void
    {
        $parent = $this->order('approved');
        $this->post(route('delivery.split', $parent), [
            'items' => [['part_number' => 'PART-A', 'quantity' => 100]],
        ])->assertSessionHas('success');
        $child = $parent->childDeliveryOrders()->sole();
        $child->update(['status' => 'processing']);
        if ($fulfilled) {
            $child->items()->update(['fulfilled_quantity' => 50]);
        } else {
            $this->legacyWithdrawal((string) $child->id);
        }

        $this->post(route('delivery.restore-split', $child))->assertSessionHas('error');

        $this->assertSame('partial', $parent->fresh()->status);
        $this->assertSame(100, (int) $parent->items()->sole()->quantity);
        $this->assertFalse($child->fresh()->trashed());
        $this->assertSame('processing', $child->fresh()->status);
        $this->assertSame(100, (int) $child->items()->sole()->quantity);
        $this->assertSame($fulfilled ? 50 : 0, (int) $child->items()->sole()->fulfilled_quantity);
    }

    public static function parentPickingStates(): array
    {
        return [
            'scanning' => ['scanning', 'Restore Split ditolak karena DO induk memiliki sesi picking aktif.'],
            'blocked' => ['blocked', 'Restore Split ditolak karena DO induk memiliki sesi picking aktif.'],
            'completed' => ['completed', 'Restore Split ditolak karena DO induk sudah selesai.'],
        ];
    }

    #[DataProvider('parentPickingStates')]
    public function test_restore_does_not_change_an_active_or_completed_parent(string $sessionStatus, string $error): void
    {
        $parent = $this->order('approved');
        $this->post(route('delivery.split', $parent), [
            'items' => [['part_number' => 'PART-A', 'quantity' => 100]],
        ])->assertSessionHas('success');
        $child = $parent->childDeliveryOrders()->sole();

        PartSetting::create(['part_number' => 'PART-A', 'qty_box' => 100]);
        $pallet = Pallet::create(['pallet_number' => 'PLT-RESTORE-005']);
        StockLocation::create(['pallet_id' => $pallet->id, 'warehouse_location' => 'RESTORE-01', 'stored_at' => now()]);
        PalletItem::create(['pallet_id' => $pallet->id, 'part_number' => 'PART-A', 'box_quantity' => 1, 'pcs_quantity' => 100]);
        $box = Box::create([
            'box_number' => '92005001', 'part_number' => 'PART-A', 'pcs_quantity' => 100,
            'qty_box' => 100, 'qr_code' => '92005001|PART-A|100', 'user_id' => $this->admin->id,
        ]);
        $pallet->boxes()->attach($box->id);

        $sessionId = $this->postJson(route('delivery.pick.start', $parent))->assertOk()->json('session_id');
        $session = $parent->pickSessions()->findOrFail($sessionId);
        $this->postJson(route('delivery.pick.scan.submit', $session), ['box_number' => $box->box_number])
            ->assertOk()->assertJsonPath('success', true);

        $completed = $sessionStatus === 'completed';
        if ($completed) {
            $this->postJson(route('delivery.pick.complete', $session))->assertOk()->assertJsonPath('success', true);
        } elseif ($sessionStatus === 'blocked') {
            $session->update(['status' => 'blocked']);
        }
        $parentStatus = $parent->fresh()->status;

        $this->post(route('delivery.restore-split', $child))->assertSessionHas('error', $error);

        $this->assertSame($parentStatus, $parent->fresh()->status);
        $this->assertSame(100, (int) $parent->items()->sole()->quantity);
        $this->assertSame($completed ? 100 : 0, (int) $parent->items()->sole()->fulfilled_quantity);
        $this->assertSame('approved', $child->fresh()->status);
        $this->assertFalse($child->fresh()->trashed());
        $this->assertSame(100, (int) $child->items()->sole()->quantity);
        $this->assertSame($sessionStatus, $session->fresh()->status);
        $this->assertSame('scanned', $session->items()->sole()->status);
        $this->assertSame($completed, $box->fresh()->is_withdrawn);
        $this->assertDatabaseCount('stock_withdrawals', $completed ? 1 : 0);
    }

    public function test_restore_returns_quantity_when_the_parent_has_not_started_picking(): void
    {
        $parent = $this->order('approved');
        $this->post(route('delivery.split', $parent), [
            'items' => [['part_number' => 'PART-A', 'quantity' => 100]],
        ])->assertSessionHas('success');
        $child = $parent->childDeliveryOrders()->sole();

        $this->post(route('delivery.restore-split', $child))->assertSessionHas('success');

        $this->assertSame('approved', $parent->fresh()->status);
        $this->assertSame(200, (int) $parent->items()->sole()->quantity);
        $this->assertSame(0, (int) $parent->items()->sole()->fulfilled_quantity);
        $this->assertSoftDeleted($child);
        $this->assertDatabaseCount('stock_withdrawals', 0);
    }
}
