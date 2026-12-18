<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Box;
use App\Models\ExportMasterLocation;
use App\Models\ExportStockBox;
use App\Models\MasterLocation;
use App\Models\Pallet;
use App\Models\PartSetting;
use App\Models\User;
use App\Services\ExportStockReceivingService;
use App\Support\AuditLogPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class StockBoxDeletionBatchTest extends TestCase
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

    private function localPallet(string $location): Pallet
    {
        $pallet = Pallet::create(['pallet_number' => 'PAL-'.$location]);
        $master = MasterLocation::create(['code' => $location, 'is_occupied' => true, 'current_pallet_id' => $pallet->id]);
        $pallet->stockLocation()->create(['warehouse_location' => $location, 'master_location_id' => $master->id, 'stored_at' => now()]);

        return $pallet;
    }

    private function localBox(string $number, Pallet $pallet, array $attributes = []): Box
    {
        $box = Box::create($attributes + [
            'box_number' => $number, 'part_number' => 'BATCH-L', 'pcs_quantity' => 10,
            'user_id' => $this->admin->id, 'qr_code' => $number, 'expired_status' => 'active',
        ]);
        $pallet->boxes()->attach($box);
        $item = $pallet->items()->firstOrNew(['part_number' => $box->part_number]);
        $item->box_quantity++;
        $item->pcs_quantity += $box->pcs_quantity;
        $item->save();

        return $box;
    }

    private function exportBox(string $number, array $destination): ExportStockBox
    {
        PartSetting::firstOrCreate(['part_number' => 'BATCH-E'], ['qty_box' => 10]);
        $service = app(ExportStockReceivingService::class);
        $box = $service->receive([
            'box_number' => $number, 'part_number' => 'BATCH-E', 'receive_token' => Str::uuid()->toString(),
        ], $this->admin, false, now()->subDay());

        return $service->place($box->id, $destination + [
            'revision' => $box->revision, 'request_token' => Str::uuid()->toString(),
        ], $this->admin);
    }

    private function confirm(string $scope, string $token, array $numbers = [])
    {
        return $this->postJson(route($scope.'.box-delete-batch-confirm'), [
            'token' => $token, 'box_numbers' => $numbers, 'confirmed' => true, 'reason' => 'Koreksi inventaris uji',
        ]);
    }

    public function test_local_review_only_deletes_the_eligible_selection_and_preserves_physical_expired_stock(): void
    {
        $firstPallet = $this->localPallet('BULK-L1');
        $secondPallet = $this->localPallet('BULK-L2');
        $first = $this->localBox('00070001', $firstPallet);
        $second = $this->localBox('00070002', $secondPallet);
        $expired = $this->localBox('00070003', $secondPallet, ['expired_status' => 'expired']);
        $preview = $this->postJson(route('stock-view.box-delete-batch-preview'), [
            'box_numbers' => [$first->box_number, '00079999', $second->box_number],
        ])->assertOk()->assertJsonPath('count', 2)->assertJsonPath('pcs', 20)
            ->assertJsonPath('locations', ['BULK-L1'])->assertJsonPath('rows.0.number', '00070001')
            ->assertJsonPath('rows.1.reason', 'Box tidak ditemukan atau sudah dihapus.');
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);

        $numbers = [$first->box_number, $second->box_number];
        $reference = $this->confirm('stock-view', $preview->json('token'), $numbers)->assertOk()->assertJsonPath('count', 2)->json('reference');
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNotSoftDeleted($expired);
        $this->assertSoftDeleted($firstPallet);
        $this->assertNotSoftDeleted($secondPallet);
        $this->assertDatabaseHas('master_locations', ['code' => 'BULK-L1', 'is_occupied' => false, 'current_pallet_id' => null]);
        $this->assertDatabaseHas('master_locations', ['code' => 'BULK-L2', 'is_occupied' => true, 'current_pallet_id' => $secondPallet->id]);
        $this->assertDatabaseHas('pallet_items', ['pallet_id' => $secondPallet->id, 'box_quantity' => 1, 'pcs_quantity' => 10]);
        $this->confirm('stock-view', $preview->json('token'), $numbers)->assertUnprocessable();
        $logs = AuditLog::where('action', 'box_deleted_by_stock_view')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertSame($reference, $log->getNewValuesArray()['batch_reference']);
            $this->assertSame('Koreksi inventaris uji', $log->getNewValuesArray()['reason']);
            $this->assertSame($this->admin->id, $log->user_id);
            $this->assertContains(['label' => 'Referensi Penghapusan', 'value' => $reference], AuditLogPresenter::present($log)['facts']);
        }
    }

    public function test_local_confirmation_aborts_when_an_extra_box_changes_the_projected_location_release(): void
    {
        $pallet = $this->localPallet('BULK-L3');
        $first = $this->localBox('00070010', $pallet);
        $second = $this->localBox('00070011', $pallet);
        $token = $this->postJson(route('stock-view.box-delete-batch-preview'), [
            'box_numbers' => [$first->box_number, $second->box_number],
        ])->assertOk()->assertJsonPath('locations', ['BULK-L3'])->json('token');
        $this->localBox('00070012', $pallet);

        $this->confirm('stock-view', $token, [$first->box_number, $second->box_number])
            ->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'box_deleted_by_stock_view']);
    }

    public function test_local_audit_failure_on_the_second_box_rolls_back_the_first_box_and_its_location(): void
    {
        $firstPallet = $this->localPallet('BULK-L5');
        $secondPallet = $this->localPallet('BULK-L6');
        $first = $this->localBox('00070030', $firstPallet);
        $second = $this->localBox('00070031', $secondPallet);
        $token = $this->postJson(route('stock-view.box-delete-batch-preview'), [
            'box_numbers' => [$first->box_number, $second->box_number],
        ])->assertOk()->json('token');

        Event::listen('eloquent.creating: '.AuditLog::class, function (AuditLog $log) use ($second) {
            if ($log->action === 'box_deleted_by_stock_view' && $log->model_id === $second->id) {
                throw new RuntimeException('Simulasi penyimpanan audit gagal.');
            }
        });

        $this->confirm('stock-view', $token, [$first->box_number, $second->box_number])->assertServerError();
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);
        $this->assertNotSoftDeleted($firstPallet);
        $this->assertDatabaseHas('pallet_items', ['pallet_id' => $firstPallet->id, 'box_quantity' => 1, 'pcs_quantity' => 10]);
        $this->assertDatabaseHas('master_locations', ['code' => 'BULK-L5', 'is_occupied' => true, 'current_pallet_id' => $firstPallet->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'box_deleted_by_stock_view']);
    }

    public function test_export_batch_aborts_on_changed_revision_then_deletes_both_after_a_new_review(): void
    {
        $location = ExportMasterLocation::create(['code' => 'BULK-E1']);
        $first = $this->exportBox('00071001', ['location_id' => $location->id]);
        $pallet = $first->currentPallet;
        $second = $this->exportBox('00071002', ['pallet_id' => $pallet->id]);
        $preview = route('export.stock.box-delete-batch-preview');
        $selection = ['box_numbers' => [$first->box_number, $second->box_number]];
        $token = $this->postJson($preview, $selection)->assertOk()->assertJsonPath('locations', ['BULK-E1'])->json('token');
        $second->increment('revision');

        $this->confirm('export.stock', $token, $selection['box_numbers'])->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);
        $this->assertTrue($location->fresh()->is_occupied);
        $this->assertDatabaseMissing('audit_logs', ['type' => 'export_stock_admin', 'action' => 'deleted']);

        $newToken = $this->postJson($preview, $selection)->assertOk()->json('token');
        $reference = $this->confirm('export.stock', $newToken, $selection['box_numbers'])->assertOk()->assertJsonPath('count', 2)->json('reference');
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNotNull($pallet->fresh()->retired_at);
        $this->assertFalse($location->fresh()->is_occupied);
        $logs = AuditLog::where('type', 'export_stock_admin')->where('action', 'deleted')->get();
        $this->assertCount(2, $logs);
        $this->assertSame([$reference, $reference], $logs->map(fn ($log) => $log->getNewValuesArray()['batch_reference'])->all());
        $this->get(route('export.stock.box-history', ['box_number' => $first->box_number]))->assertOk()->assertSee($reference);
    }

    public function test_preview_and_confirmation_require_permission_and_the_original_actor_and_scope(): void
    {
        $pallet = $this->localPallet('BULK-L4');
        $box = $this->localBox('00070020', $pallet);
        $preview = route('stock-view.box-delete-batch-preview');
        $selection = ['box_numbers' => [$box->box_number]];
        $this->get(route('stock-view.index', ['view_mode' => 'box_id']))->assertOk()->assertSee('data-bulk-toggle', false);
        $token = $this->postJson($preview, $selection)->assertOk()->json('token');

        $this->confirm('export.stock', $token)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->actingAs(User::factory()->create(['role' => 'supervisi']));
        $this->confirm('stock-view', $token)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->actingAs(User::factory()->create(['role' => 'warehouse_operator']));
        $this->get(route('stock-view.index', ['view_mode' => 'box_id']))->assertOk()->assertDontSee('data-bulk-toggle', false);
        $this->postJson($preview, $selection)->assertForbidden();
        $this->confirm('stock-view', $token)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'export_operator']));
        $this->postJson(route('export.stock.box-delete-batch-preview'), $selection)->assertForbidden();
        $this->confirm('export.stock', $token)->assertForbidden();
        $this->assertNotSoftDeleted($box);
    }

    public function test_local_deletion_accepts_more_than_one_query_chunk_and_verifies_the_exact_selection(): void
    {
        $pallet = $this->localPallet('BULK-MANY');
        $numbers = [];
        foreach (range(97001, 97501) as $number) {
            $numbers[] = $this->localBox(sprintf('%08d', $number), $pallet)->box_number;
        }
        $preview = route('stock-view.box-delete-batch-preview');
        $this->postJson($preview, ['box_numbers' => [...$numbers, $numbers[0]]])
            ->assertUnprocessable()->assertJsonValidationErrors('box_numbers.501');
        $token = $this->postJson($preview, ['box_numbers' => $numbers])->assertOk()
            ->assertJsonPath('count', 501)->assertJsonPath('locations', ['BULK-MANY'])->json('token');
        $this->assertLessThan(1000, strlen($token));
        $this->confirm('stock-view', $token, array_slice($numbers, 1))->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertSame(501, $pallet->storedBoxes()->count());
        $reference = $this->confirm('stock-view', $token, $numbers)->assertOk()->assertJsonPath('count', 501)->json('reference');
        $this->assertSoftDeleted($pallet);
        $this->assertSame(501, AuditLog::where('action', 'box_deleted_by_stock_view')
            ->where('new_values->batch_reference', $reference)->count());
    }
}
