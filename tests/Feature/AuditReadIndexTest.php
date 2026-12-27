<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuditReadIndexer;
use App\Services\AuditTrailActivities;
use App\Services\AuditTrailSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditReadIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_compaction_keeps_legacy_case_variant_keys_on_the_source_path(): void
    {
        $search = app(AuditTrailSearch::class);

        $this->assertSame('["valid-part"]', $search->mysqlIndexText('{"history":{"part_number":"valid-part"}}'));
        $this->assertNull($search->mysqlIndexText('{"history":{"PART_NUMBER":"case-variant"}}'));
        $this->assertNull($search->mysqlIndexText('{"part_number":"lower","PART_NUMBER":"upper"}'));
    }

    public function test_numbered_pages_filters_and_search_match_the_source(): void
    {
        $actor = User::factory()->create(['name' => 'Historis Operator']);
        $first = $this->record('other', 'pallet_deleted_by_stock_view', '2026-10-01 23:59:59', ['batch_reference' => 'batch-a']);
        $second = $this->record('other', 'box_deleted_by_stock_view', '2026-10-02 00:00:01', [
            'batch_reference' => 'batch-a', 'delivery_order_id' => 183, 'boxes' => [['part_number' => 'Ékspor-14'], ['box_number' => '00004012']],
        ], ['reason' => 'Kata %_ Dan !'], $actor->id);
        $this->record('stock_input', 'created', '2026-10-02 00:00:01', ['part_numbers' => ['LIST-only'], 'hidden' => 'secret']);
        $this->record('other', 'updated', '2026-10-03 12:00:00', null, null, null, 'deskripsi khusus');
        $withoutTimestamp = $this->record('other', 'updated', null, ['reason' => "sebelum\0sesudah", 'part_number' => 'after-boundary']);
        $this->record('other', 'updated', '2026-10-01 15:00:00', ['part_number' => "joined\nline", 'reason' => 'before-boundary']);
        $this->record('other', 'updated', '2026-10-04 15:00:00', null, ['delivery_order_id' => '37']);
        $this->record('stock_input', 'box_deleted_by_stock_view', '2026-10-04 15:00:00', ['part_number' => 'legacy-action']);
        $exportFilters = ['q' => '00004012', 'action' => 'pallet_deleted_by_stock_view'];
        $activities = app(AuditTrailActivities::class);
        $this->assertSame([$first, $second], $activities->exportQuery($exportFilters)->orderBy('id')->pluck('id')->all());
        $this->build();
        $this->assertSame([$first, $second], $activities->exportQuery($exportFilters)->orderBy('id')->pluck('id')->all());

        $filterSets = [[], ['start_date' => '2026-10-01', 'end_date' => '2026-10-01'],
            ['q' => '00004012', 'action' => 'pallet_deleted_by_stock_view'], ['q' => '#'.$first], ['q' => '#'.$second],
            ['q' => 'Ekspor'], ['q' => '14'], ['q' => 'LIST-only'], ['q' => '%_ Dan !'], ['q' => 'secret'],
            ['q' => 'Historis'], ['q' => 'deskripsi'], ['q' => 'after-boundary'], ['q' => 'sesudah'],
            ['q' => "joined\nline"], ['q' => "boundary\x1fafter"], ['user_id' => $actor->id], ['q' => 'TRX-12'],
            ['q' => 'DO #183'], ['q' => 'DO #037'], ['q' => '183'], ['q' => '37'], ['q' => 'legacy-action']];
        $this->compare($filterSets, [1, 2, 3, 9], 2);
        Paginator::currentPageResolver(fn () => 1);
        $this->actingAs(User::factory()->create(['role' => 'supervisi']))
            ->get(route('audit.index'))->assertOk()->assertSee('Tidak tercatat')->assertSee(route('audit.show', $withoutTimestamp), false);
    }

    public function test_failed_transaction_leaves_no_journal_change_and_the_page_refreshes_committed_writes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->build();
        DB::beginTransaction();
        $this->record('other', 'updated', '2026-10-01 12:00:00', ['reason' => 'rolled-back']);
        DB::rollBack();
        $this->assertDatabaseCount('audit_read_dirty', 0);
        $log = $this->record('other', 'updated', '2026-10-01 12:00:00', ['reason' => 'committed-needle']);
        $this->assertDatabaseHas('audit_read_dirty', ['kind' => 'l', 'source_id' => $log]);
        $this->actingAs($admin)->get(route('audit.index', ['q' => 'committed-needle']))->assertOk()
            ->assertViewHas('auditLogs', fn ($page) => $page->total() === 1 && $page->first()->id === $log);
        $this->assertDatabaseHas('audit_read_members', ['audit_id' => $log]);
        $this->assertDatabaseCount('audit_read_dirty', 0);
    }

    public function test_repeated_values_count_activities_once_and_follow_member_changes(): void
    {
        $actor = User::factory()->create(['name' => 'Operator Gudang']);
        $pairs = [];
        foreach (range(1, 4) as $group) {
            $batch = 'atom-batch-'.$group;
            $pairs[] = $this->record('other', 'box_deleted_by_stock_view', '2026-10-02 12:00:00', [
                'batch_reference' => $batch, 'part_number' => 'Shared %_ Label', 'reason' => 'Shared Audit Detail',
            ]);
            $this->record('other', 'pallet_deleted_by_stock_view', '2026-10-03 12:00:00', [
                'batch_reference' => $batch, 'part_number' => 'Shared %_ Label', 'reason' => 'Shared Audit Detail',
            ]);
        }
        $live = $this->record('other', 'updated', null, ['reason' => 'Ékspor "uniquely"'], user: $actor->id);
        $exports = ['q' => 'shared %_ label', 'action' => 'pallet_deleted_by_stock_view'];
        $activity = app(AuditTrailActivities::class);
        $before = $activity->exportQuery($exports)->orderBy('id')->pluck('id')->all();
        $this->build(50);

        if (DB::table('audit_read_state')->first()->search_atoms ?? false) {
            $label = DB::getDriverName() === 'sqlite' ? 'shared %_ label' : '["Shared %_ Label"]';
            $this->assertDatabaseHas('audit_read_search_atoms', ['value' => $label, 'activity_count' => 4]);
        }
        $this->assertSame($before, $activity->exportQuery($exports)->orderBy('id')->pluck('id')->all());
        $filters = [['q' => 'shared %_ label'], ['q' => 'shared'], $exports, ['q' => 'labelshared'], ['q' => 'uniquely"']];
        $this->compare($filters, [1, 2, 3], 2);

        $actor->update(['name' => 'Shared %_ Label']);
        DB::table('audit_logs')->where('id', $pairs[0])->delete();
        DB::table('audit_logs')->where('id', $pairs[1])->update(['new_values' => '{"reason":"new shared detail"}']);
        $this->assertSame(2, app(AuditReadIndexer::class)->refresh(50));
        $this->compare($filters, [1, 2, 3], 2);
        $this->assertDatabaseHas('audit_logs', ['id' => $live]);
    }

    public function test_dirty_raw_writes_fall_back_then_refresh_with_moving_groups_and_new_headers(): void
    {
        $first = $this->record('expired_box', 'sent_qa', '2026-10-01 12:00:00', ['id' => 71]);
        $this->record('other', 'updated', '2026-10-01 12:00:00', ['reason' => 'existing']);
        $this->build();
        $header = $this->record('expired_box', 'bulk_start', '2026-10-02 12:00:00', ['handling_ids' => [71]]);
        $filters = [[], ['q' => '#'.$first], ['start_date' => '2026-10-01', 'end_date' => '2026-10-01']];
        $this->compare($filters, [1, 3], 2);
        $indexer = app(AuditReadIndexer::class);
        $this->assertSame(0, $indexer->refresh(50, inline: true));
        $this->assertSame(1, $indexer->refresh(50));
        $this->assertSame('expired:'.$header, DB::table('audit_read_members')->where('audit_id', $first)->value('activity_key'));
        $this->compare($filters, [1, 2, 3], 2);

        DB::table('audit_logs')->where('id', $header)->delete();
        DB::table('audit_logs')->where('id', $first)->update(['description' => 'updated-search', 'created_at' => '2026-10-05 10:11:12']);
        $this->assertSame(2, $indexer->refresh(50));
        $this->assertSame('record:'.$first, DB::table('audit_read_members')->where('audit_id', $first)->value('activity_key'));
        $this->compare([...$filters, ['q' => 'updated-search']], [1, 2], 2);
        $this->assertDatabaseCount('audit_read_dirty', 0);
    }

    private function compare(array $filterSets, array $pages, int $size): void
    {
        $audit = app(AuditTrailActivities::class);
        foreach ($filterSets as $filters) {
            foreach ($pages as $number) {
                Paginator::currentPageResolver(fn () => $number);
                $source = $audit->paginateSource($filters, $size);
                $indexed = $audit->paginate($filters, $size);
                $compare = fn ($page) => $page->map(fn ($log) => [$log->id, $log->activity_member_count, $log->activity_box_count])->all();
                $this->assertSame($source->total(), $indexed->total(), json_encode($filters));
                $this->assertSame($compare($source), $compare($indexed), json_encode($filters));
            }
        }
    }

    private function build(int $batch = 2): void
    {
        $indexer = app(AuditReadIndexer::class);
        $indexer->begin();
        while ($indexer->buildBatch($batch) > 0) {
        }
        $this->assertDatabaseHas('audit_read_state', ['phase' => 'ready']);
        $this->assertDatabaseCount('audit_read_dirty', 0);
    }

    private function record(string $type, string $action, ?string $date, ?array $new = null, ?array $old = null, ?int $user = null, ?string $description = null): int
    {
        return DB::table('audit_logs')->insertGetId([
            'type' => $type, 'action' => $action, 'created_at' => $date, 'user_id' => $user,
            'new_values' => $new === null ? null : json_encode($new, JSON_THROW_ON_ERROR),
            'old_values' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR), 'description' => $description,
        ]);
    }
}
