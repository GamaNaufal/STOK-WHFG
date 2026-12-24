<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditTrailActivities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditTrailActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_finds_a_batch_through_any_member_and_exports_its_complete_audit(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisi', 'name' => 'Rani Warehouse']);
        $batch = ['batch_reference' => 'hapus-warehouse-01'];
        $box = $this->record('other', 'box_deleted_by_stock_view', 'Box', 21,
            ['box_number' => '00007425', 'part_number' => 'PC-456'], $batch);
        $second = $this->record('other', 'box_deleted_by_stock_view', 'Box', 22,
            ['box_number' => '00007426', 'part_number' => 'PC-999'], $batch);
        $pallet = $this->record('other', 'pallet_deleted_by_stock_view', 'Pallet', 31,
            ['pallet_number' => 'PLT-DEL-7'], $batch);
        $box->update(['user_id' => $supervisor->id]);
        $this->record('other', 'box_deleted_by_stock_view', 'Box', 23, ['box_number' => '00007427']);

        $this->actingAs($supervisor);
        foreach (['00007425', 'pc-456', 'PLT-DEL-7', 'hapus-warehouse', 'rani warehouse', '#'.$box->id] as $term) {
            $this->get(route('audit.index', ['q' => $term, 'action' => 'pallet_deleted_by_stock_view']))
                ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->total() === 1 && $page[0]->id === $second->id)
                ->assertSee('2 box terkait');
        }
        $this->get(route('audit.show', ['log' => $second, 'q' => '00007425']))
            ->assertOk()->assertSee('00007425')->assertSee('00007426')
            ->assertSee(route('audit.index', ['q' => '00007425']).'#audit-results-title', false);
        $this->assertSame([$box->id, $second->id, $pallet->id], app(AuditTrailActivities::class)
            ->searchExport(['q' => '00007425', 'action' => 'pallet_deleted_by_stock_view'])->orderBy('id')->pluck('id')->all());
        $this->get(route('audit.index', ['q' => '0']))->assertOk()
            ->assertSee(route('audit.export', ['q' => '0']), false)
            ->assertSee('value="0"', false);
    }

    public function test_search_matches_nested_snapshots_and_literal_symbols_with_safe_legacy_fallback(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisi']);
        $delivery = $this->record('stock_withdrawal', 'completed', 'DeliveryPickSession', 37, [], [
            'delivery_order_id' => 83,
            'boxes' => [['box_number' => '00007650', 'part_number' => 'PT_50%', 'warehouse_location' => 'EXP-A10']],
            'customer_name' => 'PT Contoh',
        ]);
        $this->record('other', 'updated', 'Box', 202, [], ['part_number' => 'PTX500', 'private_key' => 'UNLISTED-HIDDEN']);
        $legacy = AuditLog::create(['type' => 'other', 'action' => 'created', 'new_values' => '{invalid', 'description' => 'Catatan berkas lama']);
        $receipt = $this->record('export_receiving_batch', 'processed', 'ExportReceivingBatch', 84);
        $stockInput = $this->record('stock_input', 'created', 'StockInput', 85, [], ['part_numbers' => ['PART-ONE', 'PART-TWO']]);

        $this->actingAs($supervisor);
        foreach (['00007650', 'EXP-A10', 'pt_50%', 'PT Contoh', 'DO #83', '83'] as $term) {
            $this->get(route('audit.index', ['q' => $term]))->assertOk()
                ->assertViewHas('auditLogs', fn ($page) => $page->total() === 1 && $page[0]->id === $delivery->id);
        }
        foreach (['TRX-000084' => $receipt, 'catatan berkas lama' => $legacy, 'PART-TWO' => $stockInput] as $term => $log) {
            $this->get(route('audit.index', ['q' => $term]))->assertOk()
                ->assertViewHas('auditLogs', fn ($page) => $page->total() === 1 && $page[0]->id === $log->id);
        }
        foreach (['UNLISTED-HIDDEN', 'DO #8', 'PT_99%', 'tidak ada'] as $term) {
            $this->get(route('audit.index', ['q' => $term]))->assertOk()
                ->assertViewHas('auditLogs', fn ($page) => $page->total() === 0);
        }
    }

    public function test_exact_total_collapses_only_matching_members_of_cross_date_groups(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'supervisi']));
        $batch = ['batch_reference' => 'cross-date'];
        foreach ([10, 11] as $id) {
            $this->record('other', 'box_deleted_by_stock_view', 'Box', $id, [], $batch)
                ->forceFill(['created_at' => '2026-12-01 12:00:00'])->save();
        }
        $representative = $this->record('other', 'box_deleted_by_stock_view', 'Box', 12, [], $batch);
        $representative->forceFill(['created_at' => '2026-12-02 12:00:00'])->save();
        $this->record('stock_input', 'created', 'StockInput', 9)->forceFill(['created_at' => '2026-12-01 00:00:00'])->save();

        $filters = ['start_date' => '2026-12-01', 'end_date' => '2026-12-01'];
        $this->get(route('audit.index', $filters))->assertOk()->assertViewHas('auditLogs', fn ($page) =>
            $page->total() === 2 && $page[0]->id === $representative->id && $page[0]->activity_member_count === 3);
        $this->get(route('audit.index', $filters + ['page' => 2]))->assertOk()
            ->assertViewHas('auditLogs', fn ($page) => $page->total() === 2 && $page->isEmpty());
    }

    public function test_historical_deletions_are_grouped_before_pagination_and_show_all_box_ids(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisi']);
        $batch = ['batch_reference' => 'delete-01', 'reason' => 'Kemasan rusak'];
        $this->record('other', 'box_deleted_by_stock_view', 'Box', 1, ['box_number' => '00000001'], $batch);
        $pallet = $this->record('other', 'pallet_deleted_by_stock_view', 'Pallet', 5, ['pallet_number' => 'PLT-A'], $batch);
        for ($id = 2; $id <= 55; $id++) {
            $box = $this->record('other', 'box_deleted_by_stock_view', 'Box', $id,
                ['box_number' => sprintf('%08d', $id), 'part_number' => 'PART-A', 'pcs_quantity' => 10], $batch);
        }
        $separate = $this->record('other', 'box_deleted_by_stock_view', 'Box', 56,
            ['box_number' => '00000056', 'part_number' => 'PART-A']);
        $export = $this->record('export_stock_admin', 'deleted', 'ExportStockBox', 1,
            ['box_number' => '00000057', 'part_number' => 'PART-A'], $batch);
        for ($id = 1; $id <= 48; $id++) {
            $this->record('other', 'updated', 'Box', $id, [], ['part_number' => 'PART-A']);
        }

        $this->actingAs($supervisor)->get(route('audit.index'))
            ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->total() === 51 && $page->count() === 50)
            ->assertViewHas('summary', null)->assertSee('Muat ringkasan aktivitas')
            ->assertSee('class="pagination"', false)
            ->assertSee('href="'.route('audit.index', ['page' => 2]).'#audit-results-title" rel="next"', false);
        $this->getJson(route('audit.support', ['component' => 'summary']))->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, '<strong>51</strong>'));
        $this->get(route('audit.index', ['with_support' => 1]))->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['total_actions'] === 51);
        $this->get(route('audit.index', ['q' => 'part-a', 'page' => 2]))
            ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->count() === 1)
            ->assertSee('href="'.e(route('audit.index', ['q' => 'part-a', 'page' => 1])).'#audit-results-title" rel="prev"', false)
            ->assertSee('Hapus ID Box batch Lokal')->assertSee('55 box terkait');
        foreach ([1 => 50, 2 => 1, 3 => 0] as $number => $count) {
            $this->get(route('audit.index', ['q' => 'part-a', 'page' => $number]))
                ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->total() === 51 && $page->count() === $count);
        }
        $this->get(route('audit.index', ['action' => 'pallet_deleted_by_stock_view']))
            ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->total() === 1 && $page[0]->id === $box->id);
        $this->get(route('audit.show', ['log' => $pallet, 'page' => 2]))
            ->assertOk()->assertSee('00000001')->assertSee('00000055')->assertSee('PART-A')->assertSee('PLT-A')
            ->assertSee('Kemasan rusak')->assertDontSee('00000056')->assertDontSee('00000057')
            ->assertSee(route('audit.index', ['page' => 2]).'#audit-results-title', false);
        $this->get(route('audit.show', $separate))->assertOk()->assertDontSee('00000055');
        $this->get(route('audit.show', $export))->assertOk()->assertSee('00000057')->assertDontSee('00000055');
        $this->assertDatabaseCount('audit_logs', 106);

        $operator = User::factory()->create(['role' => 'warehouse_operator']);
        $this->actingAs($operator)->get(route('audit.show', $box))->assertForbidden();
    }

    public function test_expired_stages_and_partial_packing_receipts_remain_distinct(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisi']);
        $scope = 'expired_box';
        $handling = ['id' => 51, 'transaction_id' => 7, 'source_box_number' => '00000071', 'part_number' => 'PART-A'];
        $this->record($scope, 'qa_passed', 'Box', 901, [], $handling + ['status' => 'awaiting_packing']);
        $qa = $this->record($scope, 'bulk_qa', 'ExpiredBoxHandling', 51, [], ['transaction_id' => 7, 'handling_ids' => [51]]);
        $this->record($scope, 'packing_received', 'Box', 901, [], $handling + ['replacement_box_number' => '00000072']);
        $this->record($scope, 'replacement_created', 'Box', 902, [], ['handling_id' => 51]);
        $first = $this->record($scope, 'bulk_receive', 'ExpiredBoxHandling', 51, [], ['transaction_id' => 7, 'handling_ids' => [51]]);
        $this->record($scope, 'packing_received', 'Box', 903, [], ['id' => 52, 'transaction_id' => 7, 'source_box_number' => '00000073']);
        $second = $this->record($scope, 'bulk_receive', 'ExpiredBoxHandling', 52, [], ['transaction_id' => 7, 'handling_ids' => [52]]);
        $legacy = $this->record($scope, 'sent_qa', 'Box', 904, [], ['source_box_number' => '00000074']);
        AuditLog::create(['type' => $scope, 'action' => 'sent_qa', 'new_values' => 'old invalid JSON']);

        $this->actingAs($supervisor)->get(route('audit.index'))
            ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->total() === 5)
            ->assertSee(route('audit.show', $legacy));
        $this->get(route('audit.show', $qa))->assertOk()->assertSee('00000071')->assertDontSee('00000072');
        $this->get(route('audit.show', $first))->assertOk()->assertSee('00000072')->assertDontSee('00000073');
        $this->get(route('audit.show', $second))->assertOk()->assertSee('00000073')->assertDontSee('00000072');
    }

    public function test_related_delivery_actions_and_new_export_batches_get_distinct_activity_rows(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisi']);
        $snapshot = ['boxes' => [['box_number' => '00000081', 'part_number' => 'PART-A', 'pcs_quantity' => 10]]];
        $this->record('delivery_pick', 'completed', 'DeliveryPickSession', 17);
        $this->record('stock_withdrawal', 'completed', 'DeliveryPickSession', 17, [], $snapshot);
        $this->record('stock_withdrawal', 'reversed', 'DeliveryPickSession', 17, [], $snapshot);
        $redo = $this->record('delivery_redo', 'redo', 'DeliveryPickSession', 17);
        foreach (['00000082', '00000083'] as $id => $number) {
            $box = ['box_number' => $number, 'activity_reference' => 'shared-reference'];
            $place = $this->record('export_stock_placement', 'placed', 'ExportStockBox', $id + 1, [], $box + ['to_location' => 'EX-A']);
            $owner = $this->record('export_customer_stock', 'owner_changed', 'ExportStockBox', $id + 1,
                ['customer_name' => 'Pemilik lama'], $box + ['customer_name' => 'Pemilik baru']);
        }
        $this->record('export_stock_placement', 'placed', 'ExportStockBox', 1, [], ['box_number' => '00000084']);

        $this->actingAs($supervisor)->get(route('audit.index'))
            ->assertOk()->assertViewHas('auditLogs', fn ($page) => $page->total() === 5);
        $this->get(route('audit.show', $redo))->assertOk()->assertSee('00000081');
        $this->get(route('audit.show', $place))->assertOk()->assertSee('00000082')->assertSee('00000083')->assertSee('EX-A')->assertDontSee('00000084');
        $this->get(route('audit.show', $owner))->assertOk()->assertSee('00000082')->assertSee('00000083')
            ->assertSee('Pemilik lama')->assertSee('Pemilik baru')->assertDontSee('EX-A');
    }

    private function record(string $type, string $action, string $model, int $id, array $old = [], array $new = []): AuditLog
    {
        return AuditLog::create([
            'type' => $type, 'action' => $action, 'model' => $model, 'model_id' => $id,
            'old_values' => json_encode($old, JSON_THROW_ON_ERROR), 'new_values' => json_encode($new, JSON_THROW_ON_ERROR),
        ]);
    }
}
