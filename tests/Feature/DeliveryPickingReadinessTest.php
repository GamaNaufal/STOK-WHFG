<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\DeliveryOrder;
use App\Models\DeliveryPickSession;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\StockLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliveryPickingReadinessTest extends TestCase
{
    use RefreshDatabase;

    public static function boxCombinations(): array
    {
        return [
            'oversized not-full box' => [30, [70], [], 0],
            'skip oldest for exact quantity' => [60, [40, 30, 30], [1, 2], 0],
            'keep oldest when it can be used' => [60, [40, 30, 30, 20], [0, 3], 0],
            'match the remaining quantity' => [100, [70], [0], 30],
            'tie on stock dates chooses by box ID' => [60, [30, 30, 30], [0, 1], 0],
            'prefer assigned stock before free FIFO stock' => [30, [30, 40, 30], [2], 0, 2],
        ];
    }

    #[DataProvider('boxCombinations')]
    public function test_schedule_verification_and_start_use_the_same_selection(
        int $quantity, array $boxQuantities, array $selectedIndexes, int $fulfilled, ?int $assignedIndex = null
    ): void {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $order = DeliveryOrder::create([
            'sales_user_id' => $operator->id, 'customer_name' => 'PT Contoh', 'delivery_date' => now()->addDay(),
            'status' => 'approved',
        ]);
        $order->items()->create(['part_number' => 'P-PICK', 'quantity' => $quantity, 'fulfilled_quantity' => $fulfilled]);
        PartSetting::create(['part_number' => 'P-PICK', 'qty_box' => 100]);
        $earlier = DeliveryOrder::create([
            'sales_user_id' => $operator->id, 'customer_name' => 'Jadwal lebih awal', 'delivery_date' => today(),
            'status' => 'approved',
        ]);
        $earlier->items()->create(['part_number' => 'P-PICK', 'quantity' => $quantity - $fulfilled, 'fulfilled_quantity' => 0]);

        $pallet = Pallet::create(['pallet_number' => 'PLT-PICK']);
        StockLocation::create(['pallet_id' => $pallet->id, 'warehouse_location' => 'PICK-01', 'stored_at' => now()]);
        $boxIds = [];
        $sameReceivedDate = count(array_unique($boxQuantities)) === 1;
        foreach ($boxQuantities as $index => $pcs) {
            $number = (string) (92006000 + $index);
            $box = Box::create([
                'box_number' => $number, 'part_number' => 'P-PICK', 'pcs_quantity' => $pcs,
                'qty_box' => 100, 'qr_code' => "{$number}|P-PICK|{$pcs}", 'is_not_full' => true,
                'user_id' => $operator->id, 'created_at' => today()->subDays($sameReceivedDate ? 1 : 5 - $index),
                'assigned_delivery_order_id' => $index === $assignedIndex ? $order->id : null,
            ]);
            $pallet->boxes()->attach($box->id);
            $boxIds[] = $box->id;
        }
        // A historical pallet balance without box identities is not usable in a picking session.
        $legacy = Pallet::create(['pallet_number' => 'PLT-PICK-LEGACY']);
        StockLocation::create(['pallet_id' => $legacy->id, 'warehouse_location' => 'PICK-02', 'stored_at' => now()]);
        PalletItem::create(['pallet_id' => $legacy->id, 'part_number' => 'P-PICK',
            'box_quantity' => 1, 'pcs_quantity' => $quantity - $fulfilled]);

        $this->actingAs($operator);
        $ready = $selectedIndexes !== [];
        $schedule = $this->get(route('delivery.index'))->assertOk()->viewData('approvedOrders')->firstWhere('id', $order->id);
        $item = $schedule->items->sole();
        $this->assertSame($ready, $schedule->has_sufficient_stock);
        $this->assertSame($ready, $item->is_fulfillable);
        $this->assertSame($ready ? $quantity : 0, $item->display_fulfilled);

        $verification = $this->get(route('delivery.pick.verification'))->assertOk()->viewData('orders')->firstWhere('id', $order->id);
        $this->assertSame($ready, $verification->is_ready_to_pick);
        $this->assertSame(count($selectedIndexes), $verification->total_box_to_pick);

        $expectedIds = array_map(fn ($index) => $boxIds[$index], $selectedIndexes);
        foreach (['delivery.pick.start-verification', 'delivery.pick.start'] as $route) {
            $start = $this->postJson(route($route, $order));
            if (! $ready) {
                $start->assertUnprocessable()->assertJsonPath('message',
                    'Stok box tidak cukup untuk part P-PICK. Tidak ada kombinasi box dengan jumlah tepat.');
                $this->assertDatabaseCount('delivery_pick_sessions', 0);

                continue;
            }

            $session = DeliveryPickSession::findOrFail($start->assertOk()->json('session_id'));
            $this->assertSame($expectedIds, $session->items()->orderBy('id')->pluck('box_id')->all());
            $this->assertSame($quantity - $fulfilled, (int) $session->items()->sum('pcs_quantity'));
            $this->postJson(route('delivery.pick.cancel', $session))->assertOk();
        }
        $this->assertDatabaseCount('stock_withdrawals', 0);
    }
}
