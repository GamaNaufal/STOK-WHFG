<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\Pallet;
use App\Models\PalletItem;
use App\Models\PartSetting;
use App\Models\MasterLocation;
use App\Models\StockInput;
use App\Models\StockLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockInputSessionIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_input_location_conflict_rolls_back_new_box_and_keeps_session(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $location = MasterLocation::create([
            'code' => 'CONFLICT-A1',
            'is_occupied' => true,
        ]);
        $occupyingPallet = Pallet::create(['pallet_number' => 'PLT-CONFLICT-OWNER']);
        $location->update([
            'current_pallet_id' => $occupyingPallet->id,
        ]);
        StockLocation::create([
            'pallet_id' => $occupyingPallet->id,
            'master_location_id' => $location->id,
            'warehouse_location' => $location->code,
            'stored_at' => now(),
        ]);

        $occupyingBox = Box::create([
            'box_number' => '97000101',
            'part_number' => 'P-CONFLICT',
            'pcs_quantity' => 12,
            'qty_box' => 12,
            'qr_code' => '97000101|P-CONFLICT|12',
            'user_id' => $operator->id,
            'is_withdrawn' => false,
            'expired_status' => 'active',
        ]);
        $occupyingPallet->boxes()->attach($occupyingBox->id);

        $newPallet = Pallet::create(['pallet_number' => 'PLT-CONFLICT-NEW']);
        $response = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $newPallet->id,
                'current_pallet_source' => 'new',
                'scanned_boxes' => [[
                    'box_number' => '97000102',
                    'part_number' => 'P-CONFLICT',
                    'pcs_quantity' => 12,
                    'qty_box' => 12,
                    'is_not_full' => false,
                ]],
            ])
            ->postJson(route('stock-input.store'), [
                'pallet_id' => $newPallet->id,
                'location_id' => $location->id,
                'warehouse_location' => $location->code,
            ]);

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => "Lokasi {$location->code} sudah terisi oleh palet aktif {$occupyingPallet->pallet_number}!",
            ]);

        $this->assertDatabaseMissing('boxes', ['box_number' => '97000102']);
        $this->assertDatabaseMissing('pallet_boxes', ['pallet_id' => $newPallet->id]);
        $this->assertDatabaseMissing('stock_locations', ['pallet_id' => $newPallet->id]);
        $this->assertDatabaseHas('stock_locations', [
            'pallet_id' => $occupyingPallet->id,
            'master_location_id' => $location->id,
        ]);
        $this->assertDatabaseHas('master_locations', [
            'id' => $location->id,
            'current_pallet_id' => $occupyingPallet->id,
            'is_occupied' => true,
        ]);
        $this->assertSame('new', session('current_pallet_source'));
        $this->assertSame($newPallet->id, (int) session('current_pallet_id'));
        $this->assertNotEmpty(session('scanned_boxes'));
    }

    public function test_select_existing_pallet_does_not_move_items_between_existing_pallets(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);

        $palletA = Pallet::create(['pallet_number' => 'PLT-SI-A']);
        $palletB = Pallet::create(['pallet_number' => 'PLT-SI-B']);

        StockLocation::create([
            'pallet_id' => $palletA->id,
            'warehouse_location' => 'S1',
            'stored_at' => now(),
        ]);
        StockLocation::create([
            'pallet_id' => $palletB->id,
            'warehouse_location' => 'S2',
            'stored_at' => now(),
        ]);

        $boxA = Box::create([
            'box_number' => '97010100',
            'part_number' => 'P-SI-A',
            'pcs_quantity' => 10,
            'qty_box' => 1,
            'qr_code' => '97010100|P-SI-A|10',
            'user_id' => $operator->id,
            'is_withdrawn' => false,
            'expired_status' => 'active',
        ]);

        $boxB = Box::create([
            'box_number' => '97010200',
            'part_number' => 'P-SI-B',
            'pcs_quantity' => 20,
            'qty_box' => 1,
            'qr_code' => '97010200|P-SI-B|20',
            'user_id' => $operator->id,
            'is_withdrawn' => false,
            'expired_status' => 'active',
        ]);

        $palletA->boxes()->attach($boxA->id);
        $palletB->boxes()->attach($boxB->id);

        PalletItem::create([
            'pallet_id' => $palletA->id,
            'part_number' => 'P-SI-A',
            'box_quantity' => 1,
            'pcs_quantity' => 10,
        ]);
        PalletItem::create([
            'pallet_id' => $palletB->id,
            'part_number' => 'P-SI-B',
            'box_quantity' => 1,
            'pcs_quantity' => 20,
        ]);

        $response = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $palletA->id,
                'current_pallet_source' => 'existing',
                'scanned_boxes' => [],
            ])
            ->postJson(route('stock-input.select-existing-pallet'), [
                'pallet_id' => $palletB->id,
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('pallet_items', [
            'pallet_id' => $palletA->id,
            'part_number' => 'P-SI-A',
            'box_quantity' => 1,
            'pcs_quantity' => 10,
        ]);
        $this->assertDatabaseHas('pallet_items', [
            'pallet_id' => $palletB->id,
            'part_number' => 'P-SI-B',
            'box_quantity' => 1,
            'pcs_quantity' => 20,
        ]);
        $this->assertDatabaseMissing('pallet_items', [
            'pallet_id' => $palletB->id,
            'part_number' => 'P-SI-A',
        ]);
    }

    public function test_scan_part_preview_does_not_persist_box_or_pallet_items_before_store(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);

        $pallet = Pallet::create(['pallet_number' => 'PLT-SI-PREVIEW']);
        StockLocation::create([
            'pallet_id' => $pallet->id,
            'warehouse_location' => 'S3',
            'stored_at' => now(),
        ]);

        PartSetting::create([
            'part_number' => 'P-SI-PREVIEW',
            'qty_box' => 12,
        ]);

        $scanBox = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $pallet->id,
                'current_pallet_source' => 'existing',
            ])
            ->postJson(route('stock-input.scan-barcode'), [
                'barcode' => '97020100',
            ]);

        $scanBox->assertOk()->assertJson(['success' => true]);

        $scanPart = $this->actingAs($operator)->postJson(route('stock-input.scan-part'), [
            'part_number' => 'P-SI-PREVIEW',
        ]);

        $scanPart->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseMissing('boxes', [
            'box_number' => '97020100',
        ]);
        $this->assertDatabaseMissing('pallet_items', [
            'pallet_id' => $pallet->id,
            'part_number' => 'P-SI-PREVIEW',
        ]);

        $this->actingAs($operator)->postJson(route('stock-input.clear-session'))->assertOk();

        $this->assertDatabaseMissing('boxes', [
            'box_number' => '97020100',
        ]);
        $this->assertDatabaseMissing('pallet_items', [
            'pallet_id' => $pallet->id,
            'part_number' => 'P-SI-PREVIEW',
        ]);
    }

    public function test_scan_barcode_skips_pallet_number_used_by_soft_deleted_pallet(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $deletedPallet = Pallet::create(['pallet_number' => 'PLT-559']);
        $deletedPallet->delete();

        $response = $this->actingAs($operator)->postJson(route('stock-input.scan-barcode'), [
            'barcode' => '97020101',
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
            'pallet_number' => 'PLT-560',
        ]);
        $this->assertDatabaseHas('pallets', [
            'pallet_number' => 'PLT-560',
            'deleted_at' => null,
        ]);
    }

    public function test_scan_qr_preview_does_not_persist_pallet_item_or_attachment_before_store(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);

        $pallet = Pallet::create(['pallet_number' => 'PLT-SI-QR']);
        StockLocation::create([
            'pallet_id' => $pallet->id,
            'warehouse_location' => 'S4',
            'stored_at' => now(),
        ]);

        $box = Box::create([
            'box_number' => '97030100',
            'part_number' => 'P-SI-QR',
            'pcs_quantity' => 30,
            'qty_box' => 1,
            'qr_code' => '97030100|P-SI-QR|30',
            'user_id' => $operator->id,
            'is_withdrawn' => false,
            'expired_status' => 'active',
        ]);

        $response = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $pallet->id,
                'current_pallet_source' => 'existing',
            ])
            ->postJson(route('stock-input.scan-box'), [
                'qr_data' => '97030100|P-SI-QR|30',
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseMissing('pallet_items', [
            'pallet_id' => $pallet->id,
            'part_number' => 'P-SI-QR',
        ]);
        $this->assertDatabaseMissing('pallet_boxes', [
            'pallet_id' => $pallet->id,
            'box_id' => $box->id,
        ]);
    }

    public function test_store_rejects_when_request_pallet_does_not_match_active_session_pallet(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);

        $activePallet = Pallet::create(['pallet_number' => 'PLT-SI-ACTIVE']);
        $otherPallet = Pallet::create(['pallet_number' => 'PLT-SI-OTHER']);

        StockLocation::create([
            'pallet_id' => $activePallet->id,
            'warehouse_location' => 'S5',
            'stored_at' => now(),
        ]);
        StockLocation::create([
            'pallet_id' => $otherPallet->id,
            'warehouse_location' => 'S6',
            'stored_at' => now(),
        ]);

        $response = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $activePallet->id,
                'current_pallet_source' => 'existing',
                'scanned_boxes' => [
                    [
                        'box_number' => '97040100',
                        'part_number' => 'P-SI-MISMATCH',
                        'pcs_quantity' => 40,
                        'qty_box' => 40,
                        'is_not_full' => false,
                        'delivery_order_id' => null,
                    ],
                ],
            ])
            ->postJson(route('stock-input.store'), [
                'pallet_id' => $otherPallet->id,
            ]);

        $response->assertStatus(422)->assertJson([
            'success' => false,
        ]);

        $this->assertDatabaseMissing('boxes', [
            'box_number' => '97040100',
        ]);
        $this->assertDatabaseCount('stock_inputs', 0);
    }

    public function test_store_rejects_location_override_for_existing_pallet(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);

        $existingPallet = Pallet::create(['pallet_number' => 'PLT-SI-LOC-EXIST']);
        StockLocation::create([
            'pallet_id' => $existingPallet->id,
            'warehouse_location' => 'S7',
            'stored_at' => now(),
        ]);

        $targetLocation = \App\Models\MasterLocation::create([
            'code' => 'S8',
            'is_occupied' => false,
        ]);

        $response = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $existingPallet->id,
                'current_pallet_source' => 'existing',
                'scanned_boxes' => [
                    [
                        'box_number' => '97050100',
                        'part_number' => 'P-SI-OVERRIDE',
                        'pcs_quantity' => 50,
                        'qty_box' => 50,
                        'is_not_full' => false,
                        'delivery_order_id' => null,
                    ],
                ],
            ])
            ->postJson(route('stock-input.store'), [
                'pallet_id' => $existingPallet->id,
                'location_id' => $targetLocation->id,
                'warehouse_location' => 'S8',
            ]);

        $response->assertStatus(422)->assertJson([
            'success' => false,
        ]);

        $this->assertDatabaseMissing('boxes', [
            'box_number' => '97050100',
        ]);
        $this->assertDatabaseHas('master_locations', [
            'id' => $targetLocation->id,
            'is_occupied' => 0,
            'current_pallet_id' => null,
        ]);
    }

    public function test_new_pallet_store_rejects_free_text_location_without_master_location_id(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $pallet = Pallet::create(['pallet_number' => 'PLT-SI-FREE-TEXT']);

        $response = $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $pallet->id,
                'current_pallet_source' => 'new',
                'scanned_boxes' => [
                    [
                        'box_number' => '97060100',
                        'part_number' => 'P-SI-FREE-TEXT',
                        'pcs_quantity' => 50,
                        'qty_box' => 50,
                        'is_not_full' => false,
                        'delivery_order_id' => null,
                    ],
                ],
            ])
            ->postJson(route('stock-input.store'), [
                'pallet_id' => $pallet->id,
                'warehouse_location' => 'LOKASI-FIKTIF',
            ]);

        $response->assertStatus(422)->assertJson(['success' => false]);
        $this->assertDatabaseMissing('stock_locations', [
            'pallet_id' => $pallet->id,
        ]);
        $this->assertDatabaseMissing('boxes', [
            'box_number' => '97060100',
        ]);
    }

    public function test_scan_endpoints_and_pallet_data_return_authoritative_expected_step(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $pallet = Pallet::create(['pallet_number' => 'PLT-SI-STEP']);
        PartSetting::create([
            'part_number' => 'P-SI-STEP',
            'qty_box' => 10,
        ]);

        // Initially no pending_box -> scan-part asks for box with expected_step=barcode.
        $this->actingAs($operator)
            ->withSession([
                'current_pallet_id' => $pallet->id,
                'current_pallet_source' => 'new',
            ])
            ->postJson(route('stock-input.scan-part'), [
                'part_number' => 'P-SI-STEP',
            ])
            ->assertStatus(400)
            ->assertJson([
                'success' => false,
                'expected_step' => 'barcode',
                'pending_box_number' => null,
            ]);

        // Valid barcode scan sets pending_box -> expected_step=part.
        $this->actingAs($operator)
            ->postJson(route('stock-input.scan-barcode'), [
                'barcode' => '97070100',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'expected_step' => 'part',
                'pending_box_number' => '97070100',
            ]);

        // Second barcode scan while pending keeps expected_step=part.
        $this->actingAs($operator)
            ->postJson(route('stock-input.scan-barcode'), [
                'barcode' => '97070101',
            ])
            ->assertStatus(400)
            ->assertJson([
                'success' => false,
                'expected_step' => 'part',
                'pending_box_number' => '97070100',
            ]);

        // get-pallet-data restores expected_step=part after refresh.
        $this->actingAs($operator)
            ->getJson(route('stock-input.get-pallet-data'))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'expected_step' => 'part',
                'pending_box_number' => '97070100',
            ]);

        // Switching existing pallet while pending returns expected_step=part.
        $existingPallet = Pallet::create(['pallet_number' => 'PLT-SI-STEP-EX']);
        StockLocation::create([
            'pallet_id' => $existingPallet->id,
            'warehouse_location' => 'STEP-EX-1',
            'stored_at' => now(),
        ]);
        $existingBox = Box::create([
            'box_number' => '97070199',
            'part_number' => 'P-SI-STEP',
            'pcs_quantity' => 10,
            'qty_box' => 10,
            'qr_code' => '97070199|P-SI-STEP|10',
            'user_id' => $operator->id,
            'is_withdrawn' => false,
            'expired_status' => 'active',
        ]);
        $existingPallet->boxes()->attach($existingBox->id);

        $this->actingAs($operator)
            ->postJson(route('stock-input.select-existing-pallet'), [
                'pallet_id' => $existingPallet->id,
            ])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'expected_step' => 'part',
                'pending_box_number' => '97070100',
            ]);

        // Valid part scan clears pending_box -> expected_step=barcode.
        $this->actingAs($operator)
            ->postJson(route('stock-input.scan-part'), [
                'part_number' => 'P-SI-STEP',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'expected_step' => 'barcode',
                'pending_box_number' => null,
            ]);

        // get-pallet-data now reports expected_step=barcode.
        $this->actingAs($operator)
            ->getJson(route('stock-input.get-pallet-data'))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'expected_step' => 'barcode',
                'pending_box_number' => null,
            ]);
    }

    public function test_pending_box_without_a_pallet_returns_to_box_scan(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        PartSetting::create(['part_number' => 'P-SCAN-RESET', 'qty_box' => 10]);
        $pending = ['box_number' => '97070300', 'box_id' => null, 'expected_cycle' => 0];

        $this->actingAs($operator)->withSession(['pending_box' => $pending])
            ->postJson(route('stock-input.scan-part'), ['part_number' => 'P-SCAN-RESET'])
            ->assertStatus(400)->assertJsonPath('expected_step', 'barcode')
            ->assertSessionMissing('pending_box');

        $this->withSession(['pending_box' => $pending])
            ->getJson(route('stock-input.get-pallet-data'))
            ->assertOk()->assertJsonPath('expected_step', 'barcode')
            ->assertSessionMissing('pending_box');
    }

    public function test_150_box_and_part_pairs_preserve_exact_stock_and_audit_mapping_on_save(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'warehouse_operator']));
        $location = MasterLocation::create(['code' => 'SI-150-LOCAL']);
        $capacities = ['PART-150-A' => 10, 'PART-150-B' => 12];
        foreach ($capacities as $part => $capacity) {
            PartSetting::create(['part_number' => $part, 'qty_box' => $capacity]);
        }

        $expected = [];
        for ($index = 1; $index <= 150; $index++) {
            $number = sprintf('%08d', $index);
            $part = $index % 2 === 1 ? 'PART-150-A' : 'PART-150-B';
            $expected[$number] = ['part_number' => $part, 'pcs_quantity' => $capacities[$part]];

            $scan = $this->postJson(route('stock-input.scan-barcode'), ['barcode' => $number])
                ->assertOk()->assertJsonPath('expected_step', 'part')->assertJsonPath('pending_box_number', $number);
            if ($index === 75) {
                $this->postJson(route('stock-input.scan-part'), ['part_number' => 'UNKNOWN-150'])
                    ->assertStatus(400)->assertJsonPath('expected_step', 'part');
            }
            $this->postJson(route('stock-input.scan-part'), ['part_number' => $part])
                ->assertOk()->assertJsonPath('expected_step', 'barcode')->assertJsonPath('boxes_in_pallet', $index)
                ->assertJsonPath('box_number', $number)->assertJsonPath('pcs_quantity', $capacities[$part]);
        }

        $this->postJson(route('stock-input.scan-barcode'), ['barcode' => '00000001'])
            ->assertStatus(400)->assertJsonPath('expected_step', 'barcode');
        $this->assertDatabaseCount('boxes', 0);
        $this->assertDatabaseCount('stock_inputs', 0);

        $palletId = $scan->json('pallet_id');
        $save = $this->postJson(route('stock-input.store'), ['pallet_id' => $palletId, 'location_id' => $location->id])
            ->assertOk()->assertJsonCount(150, 'box_ids')->assertSessionMissing('scanned_boxes');
        $input = StockInput::findOrFail($save->json('stock_input_id'));
        $this->assertEquals(150, $input->box_quantity);
        $this->assertEquals(1650, $input->pcs_quantity);
        $this->assertSame($expected, $input->boxes()->orderBy('box_number')->get()
            ->mapWithKeys(fn (Box $box) => [$box->box_number => [
                'part_number' => $box->part_number, 'pcs_quantity' => (int) $box->pcs_quantity,
            ]])->all());
        $this->assertDatabaseCount('pallet_boxes', 150);
        foreach ($capacities as $part => $capacity) {
            $this->assertDatabaseHas('pallet_items', ['pallet_id' => $palletId, 'part_number' => $part,
                'box_quantity' => 75, 'pcs_quantity' => 75 * $capacity]);
        }
        $this->assertDatabaseHas('stock_locations', ['pallet_id' => $palletId, 'master_location_id' => $location->id]);
        $this->assertDatabaseHas('audit_logs', ['type' => 'stock_input', 'action' => 'created', 'model_id' => $input->id]);
    }

    public function test_read_only_notices_endpoint_skips_session_write_when_unchanged(): void
    {
        $operator = User::factory()->create(['role' => 'warehouse_operator']);

        $writes = 0;
        $store = app('session')->driver();
        $originalHandler = $store->getHandler();
        $store->setHandler(new class($originalHandler, $writes) implements \SessionHandlerInterface
        {
            public function __construct(
                private readonly \SessionHandlerInterface $inner,
                private int &$writes,
            ) {
            }

            public function open(string $path, string $name): bool
            {
                return $this->inner->open($path, $name);
            }

            public function close(): bool
            {
                return $this->inner->close();
            }

            public function read(string $id): string|false
            {
                return $this->inner->read($id);
            }

            public function write(string $id, string $data): bool
            {
                $this->writes++;

                return $this->inner->write($id, $data);
            }

            public function destroy(string $id): bool
            {
                return $this->inner->destroy($id);
            }

            public function gc(int $max_lifetime): int|false
            {
                return $this->inner->gc($max_lifetime);
            }
        });

        try {
            $this->actingAs($operator)
                ->withSession([
                    'pending_box' => [
                        'box_number' => '97070200',
                        'box_id' => null,
                        'expected_cycle' => 0,
                    ],
                ])
                ->getJson(route('stock-opname-notices'))
                ->assertOk();

            $this->assertSame(0, $writes);

            // Mutating route must still write through the restored handler.
            $this->actingAs($operator)
                ->postJson(route('stock-input.clear-session'))
                ->assertOk();

            $this->assertGreaterThanOrEqual(1, $writes);
        } finally {
            $store->setHandler($originalHandler);
        }
    }

    public function test_stock_opname_notices_does_not_overwrite_inactive_user_session_invalidation(): void
    {
        $inactive = User::factory()->create([
            'role' => 'warehouse_operator',
            'is_active' => false,
        ]);

        $this->actingAs($inactive)
            ->getJson(route('stock-opname-notices'))
            ->assertStatus(403);

        $this->assertGuest();
    }
}
