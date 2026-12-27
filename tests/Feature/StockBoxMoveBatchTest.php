<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Box, DeliveryOrder, ExportMasterLocation, ExportStockBox, MasterLocation, Pallet, PartSetting, User};
use App\Services\ExportStockReceivingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockBoxMoveBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
    }

    private function localPallet(string $code): Pallet
    {
        $pallet = Pallet::create(['pallet_number' => 'PLT-'.$code]);
        $master = MasterLocation::create(['code' => $code, 'is_occupied' => true, 'current_pallet_id' => $pallet->id]);
        $pallet->stockLocation()->create(['warehouse_location' => $code, 'master_location_id' => $master->id, 'stored_at' => now()]);

        return $pallet;
    }

    private function localBox(string $number, Pallet $pallet, array $attributes = []): Box
    {
        $box = Box::create($attributes + ['box_number' => $number, 'part_number' => 'MOVE-LOCAL', 'pcs_quantity' => 10,
            'user_id' => $this->admin->id, 'qr_code' => $number, 'expired_status' => 'active', 'created_at' => now()->subDays(5)]);
        $pallet->boxes()->attach($box);
        $item = $pallet->items()->firstOrNew(['part_number' => $box->part_number]);
        $item->box_quantity++;
        $item->pcs_quantity += $box->pcs_quantity;
        $item->save();

        return $box;
    }

    private function exportBox(string $number, string $part, string $location, int $limit): ExportStockBox
    {
        PartSetting::firstOrCreate(['part_number' => $part], ['qty_box' => 20]);
        $receiving = app(ExportStockReceivingService::class);
        $box = $receiving->receive(['box_number' => $number, 'part_number' => $part,
            'receive_token' => (string) Str::uuid()], $this->admin, receivedAt: now()->subDay());

        return $receiving->place($box->id, ['location_id' => ExportMasterLocation::create(['code' => $location])->id,
            'revision' => $box->revision, 'box_limit' => $limit, 'request_token' => (string) Str::uuid()], $this->admin);
    }

    private function review(string $scope, array $numbers, int $target)
    {
        return $this->postJson(route($scope.'.box-move-batch-preview'), ['box_numbers' => $numbers, 'pallet_id' => $target]);
    }

    private function confirm(string $scope, string $token, array $numbers = [])
    {
        return $this->postJson(route($scope.'.box-move-batch-confirm'), [
            'token' => $token, 'box_numbers' => $numbers, 'confirmed' => true,
        ]);
    }

    public function test_local_moves_two_sources_preserves_fifo_and_groups_the_audit(): void
    {
        $source = $this->localPallet('L-A');
        $second = $this->localPallet('L-B');
        $target = $this->localPallet('L-TUJUAN');
        $a = $this->localBox('00089001', $source);
        $b = $this->localBox('00089002', $second);
        $expired = $this->localBox('00089003', $second, ['expired_status' => 'expired']);
        $this->localBox('00089004', $target);
        $fifo = $a->created_at->toDateTimeString();
        $this->get(route('stock-view.index', ['view_mode' => 'box_id']))->assertOk()
            ->assertSee('Pindahkan Box')->assertSee('Tinjau Penghapusan');
        $this->getJson(route('stock-view.box-move-batch-destinations', ['q' => 'TUJUAN']))
            ->assertOk()->assertJsonCount(1, 'pallets')->assertJsonPath('pallets.0.id', $target->id)->assertJsonPath('pallets.0.count', 1);
        $numbers = [$a->box_number, $b->box_number];
        $review = $this->review('stock-view', $numbers, $target->id)->assertOk()
            ->assertJsonPath('pcs', 20)->assertJsonPath('rows.0.source.location', 'L-A')->assertJsonPath('rows.1.source.location', 'L-B');
        $token = $review->json('token');
        $reference = $this->confirm('stock-view', $token, $numbers)->assertOk()->assertJsonPath('count', 2)->json('reference');
        $this->confirm('stock-view', $token, $numbers)->assertOk()->assertJsonPath('reference', $reference);

        $this->assertSame(['00089001', '00089002', '00089004'], $target->storedBoxes()->orderBy('box_number')->pluck('box_number')->all());
        $this->assertSame([$expired->id], $second->storedBoxes()->pluck('boxes.id')->all());
        $this->assertSame($fifo, $a->fresh()->created_at->toDateTimeString());
        $this->assertSoftDeleted($source);
        $this->assertDatabaseHas('master_locations', ['code' => 'L-A', 'current_pallet_id' => null, 'is_occupied' => false]);
        $this->assertDatabaseHas('pallet_items', ['pallet_id' => $target->id, 'box_quantity' => 3, 'pcs_quantity' => 30]);
        $logs = AuditLog::where('action', 'box_moved_batch')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(1, $logs->first()->getOldValuesArray()['target_box_count']);
        $this->assertSame(3, $logs->first()->getNewValuesArray()['target_box_count']);
        $this->assertTrue($logs->firstWhere('model_id', $a->id)->getNewValuesArray()['source_released']);
        $this->assertFalse($logs->firstWhere('model_id', $b->id)->getNewValuesArray()['source_released']);
        $this->get(route('audit.index', ['q' => $b->box_number, 'action' => 'box_moved_batch']))->assertOk()
            ->assertSee('Pindah Box Batch Lokal')->assertSee('2 box terkait')
            ->assertViewHas('auditLogs', fn ($page) => $page->total() === 1);
        $this->get(route('audit.show', ['log' => $logs->first()->id]))->assertOk()
            ->assertSee('Jumlah box di pallet tujuan')->assertSee('Lokasi yang dibebaskan')
            ->assertSeeInOrder([$a->box_number, 'PLT-L-A', 'PLT-L-TUJUAN', $b->box_number, 'PLT-L-B', 'PLT-L-TUJUAN']);
    }

    public function test_local_blocks_the_whole_batch_on_assignment_stale_target_or_audit_failure(): void
    {
        $source = $this->localPallet('L-LOCK');
        $target = $this->localPallet('L-CHECK');
        $a = $this->localBox('00089101', $source);
        $b = $this->localBox('00089102', $source);
        $order = DeliveryOrder::create(['sales_user_id' => $this->admin->id, 'customer_name' => 'Customer',
            'delivery_date' => now()->addDay(), 'status' => 'approved']);
        $b->update(['assigned_delivery_order_id' => $order->id]);
        $numbers = [$a->box_number, $b->box_number];
        $this->review('stock-view', $numbers, $target->id)->assertOk()->assertJsonPath('token', null)
            ->assertJsonPath('rows.1.reason', 'Box terikat delivery atau sesi picking.');
        $b->update(['assigned_delivery_order_id' => null]);
        $legacy = $this->localPallet('L-LEGACY');
        $legacy->items()->create(['part_number' => 'MOVE-LOCAL', 'box_quantity' => 2, 'pcs_quantity' => 20]);
        $this->review('stock-view', $numbers, $legacy->id)->assertOk()->assertJsonPath('token', null)
            ->assertJsonPath('destination.count', 2)->assertJsonPath('destination.legacy_stock', true);
        $token = $this->review('stock-view', $numbers, $target->id)->assertOk()->json('token');
        $this->localBox('00089103', $target);
        $this->confirm('stock-view', $token, $numbers)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertSame(2, $source->storedBoxes()->count());
        $token = $this->review('stock-view', $numbers, $target->id)->assertOk()->json('token');
        Event::listen('eloquent.creating: '.AuditLog::class, function (AuditLog $log) use ($b) {
            if ($log->action === 'box_moved_batch' && $log->model_id === $b->id) {
                throw new \RuntimeException('Audit tidak tersedia.');
            }
        });
        $this->confirm('stock-view', $token, $numbers)->assertServerError();
        $this->assertSame(2, $source->storedBoxes()->count());
        $this->assertSame(1, $target->storedBoxes()->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'box_moved_batch']);
    }

    public function test_export_checks_destination_capacity_and_replays_without_duplicate_movements(): void
    {
        $a = $this->exportBox('00089201', 'MOVE-A', 'E-SOURCE-A', 1);
        $b = $this->exportBox('00089202', 'MOVE-B', 'E-SOURCE-B', 1);
        $stock = $this->exportBox('00089203', 'MOVE-C', 'E-TARGET', 2);
        $target = $stock->currentPallet;
        $firstSource = $a->currentPallet;
        $numbers = [$a->box_number, $b->box_number];
        $this->get(route('export.stock.index'))->assertOk()->assertSee('Pindahkan Box')->assertSee('Tinjau Penghapusan');
        $this->getJson(route('export.stock.box-move-batch-destinations', ['q' => $target->number]))->assertOk()
            ->assertJsonCount(1, 'pallets')->assertJsonPath('pallets.0.limit', 2);
        $this->review('export.stock', $numbers, $target->id)->assertOk()->assertJsonPath('token', null)
            ->assertJsonPath('destination_error', 'Jumlah box melebihi sisa kapasitas pallet tujuan.');
        $target->update(['box_limit' => 3]);
        $token = $this->review('export.stock', $numbers, $target->id)->assertOk()->json('token');
        $b->increment('revision');
        $this->confirm('export.stock', $token, $numbers)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertSame($firstSource->id, $a->fresh()->current_pallet_id);
        $token = $this->review('export.stock', $numbers, $target->id)->assertOk()->json('token');
        $reference = $this->confirm('export.stock', $token, $numbers)->assertOk()->assertJsonPath('count', 2)->json('reference');
        $this->confirm('export.stock', $token, $numbers)->assertOk()->assertJsonPath('reference', $reference);
        $this->assertSame(3, $target->boxes()->count());
        $this->assertNotNull($firstSource->fresh()->retired_at);
        $this->assertFalse(ExportMasterLocation::where('code', 'E-SOURCE-A')->sole()->is_occupied);
        $this->assertSame($a->first_received_at->toDateTimeString(), $a->fresh()->first_received_at->toDateTimeString());
        $this->assertDatabaseCount('export_stock_movements', 5);
        $this->get(route('audit.index', ['q' => $reference]))->assertOk()
            ->assertSee('Pindah Box Batch Ekspor')->assertSee('2 box terkait');
    }

    public function test_move_requires_a_grant_for_other_roles_and_token_is_bound_to_actor_and_scope(): void
    {
        $box = $this->localBox('00089301', $this->localPallet('L-AUTH'));
        $target = $this->localPallet('L-AUTH2');
        $token = $this->review('stock-view', [$box->box_number], $target->id)->assertOk()->json('token');
        $this->confirm('export.stock', $token)->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->confirm('stock-view', $token)->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'admin_warehouse']));
        $this->get(route('stock-view.index', ['view_mode' => 'box_id']))->assertOk()->assertSee('Tinjau Penghapusan')->assertDontSee('Pindahkan Box');
        $this->review('stock-view', [$box->box_number], $target->id)->assertForbidden();
        $this->confirm('stock-view', $token)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'export_operator']));
        $this->getJson(route('export.stock.box-move-batch-destinations'))->assertForbidden();
        $this->assertSame(0, $target->storedBoxes()->count());
    }

    public function test_admin_can_grant_and_revoke_batch_moves_independently_for_each_stock_scope(): void
    {
        $local = $this->localBox('00089311', $this->localPallet('MOVE-L-SOURCE'));
        $localTarget = $this->localPallet('MOVE-L-TARGET');
        $export = $this->exportBox('00089312', 'MOVE-E', 'MOVE-E-SOURCE', 1);
        $exportTarget = $this->exportBox('00089313', 'MOVE-E', 'MOVE-E-TARGET', 2)->currentPallet;
        $readPermissions = ['stock_view', 'export_stock_view'];
        $localIndex = route('stock-view.index', ['view_mode' => 'box_id']);
        $exportIndex = route('export.stock.index');

        foreach ([
            ['warehouse_operator', 'stock_box_move_batch', 'stock-view', $local, $localTarget, $localIndex, $exportIndex, 'export.stock'],
            ['export_operator', 'export_stock_box_move_batch', 'export.stock', $export, $exportTarget, $exportIndex, $localIndex, 'stock-view'],
        ] as [$role, $permission, $scope, $box, $target, $index, $otherIndex, $otherScope]) {
            $this->actingAs($this->admin)->get(route('access.index', ['role' => $role]))->assertOk()
                ->assertSee('Pindah Box Batch Lokal')->assertSee('Pindah Box Batch Ekspor');
            $this->putJson(route('access.update'), ['role' => $role, 'permissions_version' => 2, 'permissions' => [$permission]])
                ->assertUnprocessable()->assertJsonValidationErrors('permissions');
            $this->put(route('access.update'), ['role' => $role, 'permissions_version' => 2, 'permissions' => [...$readPermissions, $permission]])
                ->assertRedirect()->assertSessionHasNoErrors();

            $operator = User::factory()->create(['role' => $role]);
            $this->actingAs($operator)->get($index)->assertOk()->assertSee('Pindahkan Box')->assertDontSee('Tinjau Penghapusan');
            $this->get($otherIndex)->assertOk()->assertDontSee('Pindahkan Box');
            $this->getJson(route($otherScope.'.box-move-batch-destinations'))->assertForbidden();
            $this->getJson(route($scope.'.box-move-batch-destinations'))->assertOk();
            $this->postJson(route($scope.'.box-delete-batch-preview'), ['box_numbers' => [$box->box_number]])->assertForbidden();
            $numbers = [$box->box_number];
            $token = $this->review($scope, $numbers, $target->id)->assertOk()->json('token');
            $this->confirm($scope, $token, $numbers)->assertOk()->assertJsonPath('count', 1);
            $this->assertDatabaseHas('audit_logs', ['action' => 'box_moved_batch', 'user_id' => $operator->id]);

            $this->actingAs($this->admin)->put(route('access.update'), [
                'role' => $role, 'permissions_version' => 2, 'permissions' => $readPermissions,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->actingAs($operator)->get($index)->assertOk()->assertDontSee('Pindahkan Box');
            $this->review($scope, $numbers, $target->id)->assertForbidden();
            $this->confirm($scope, $token, $numbers)->assertForbidden();
        }
    }

    public function test_local_movement_accepts_more_than_one_query_chunk_as_one_batch(): void
    {
        $source = $this->localPallet('L-MANY');
        $target = $this->localPallet('L-MANY-DEST');
        $numbers = [];
        foreach (range(90001, 90501) as $number) {
            $numbers[] = $this->localBox(sprintf('%08d', $number), $source)->box_number;
        }

        $token = $this->review('stock-view', $numbers, $target->id)->assertOk()
            ->assertJsonPath('count', 501)->assertJsonCount(501, 'rows')->json('token');
        $this->assertLessThan(1000, strlen($token));
        $this->confirm('stock-view', $token, array_slice($numbers, 1))->assertUnprocessable()->assertJsonValidationErrors('stock');
        $reference = $this->confirm('stock-view', $token, $numbers)->assertOk()->assertJsonPath('count', 501)->json('reference');
        $this->assertSame(501, $target->storedBoxes()->count());
        $this->assertSoftDeleted($source);
        $this->assertSame(501, AuditLog::where('action', 'box_moved_batch')
            ->where('new_values->activity_reference', $reference)->count());
    }

    public function test_export_moves_and_deletes_more_than_one_hundred_boxes_without_splitting_the_audit(): void
    {
        $first = $this->exportBox('00094001', 'MOVE-LARGE', 'E-MANY', 101);
        $target = $this->exportBox('00095001', 'KEEP', 'E-MANY-DEST', 102)->currentPallet;
        $receiving = app(ExportStockReceivingService::class);
        $numbers = [$first->box_number];
        foreach (range(94002, 94101) as $number) {
            $box = $receiving->receive(['box_number' => sprintf('%08d', $number), 'part_number' => 'MOVE-LARGE',
                'receive_token' => (string) Str::uuid()], $this->admin);
            $received = $receiving->place($box->id, ['pallet_id' => $first->current_pallet_id,
                'revision' => $box->revision, 'request_token' => (string) Str::uuid()], $this->admin);
            $numbers[] = $received->box_number;
        }

        $token = $this->review('export.stock', $numbers, $target->id)->assertOk()->assertJsonPath('count', 101)->json('token');
        $reference = $this->confirm('export.stock', $token, $numbers)->assertOk()->assertJsonPath('count', 101)->json('reference');
        $this->assertSame(101, AuditLog::where('action', 'box_moved_batch')
            ->where('new_values->activity_reference', $reference)->count());
        $token = $this->postJson(route('export.stock.box-delete-batch-preview'), ['box_numbers' => $numbers])
            ->assertOk()->assertJsonPath('count', 101)->json('token');
        $reference = $this->postJson(route('export.stock.box-delete-batch-confirm'), [
            'token' => $token, 'box_numbers' => $numbers, 'reason' => 'Uji penghapusan massal', 'confirmed' => true,
        ])->assertOk()->assertJsonPath('count', 101)->json('reference');
        $this->assertSame(['00095001'], $target->boxes()->pluck('box_number')->all());
        $this->assertSame(101, AuditLog::where('type', 'export_stock_admin')->where('action', 'deleted')
            ->where('new_values->batch_reference', $reference)->count());
    }
}
