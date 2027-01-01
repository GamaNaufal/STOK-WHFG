<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class LocalStockPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function stock(int $count): void
    {
        $this->actingAs($user = User::factory()->create(['role' => 'admin']));
        $now = now();
        for ($i = 1; $i <= $count; $i++) {
            $code = sprintf('%03d', $i);
            $boxes[] = ['id' => $i, 'user_id' => $user->id, 'box_number' => sprintf('%08d', $i),
                'part_number' => 'STOCK_'.$code, 'pcs_quantity' => 10, 'qty_box' => 20, 'qr_code' => 'Q'.$code,
                'expired_status' => $i === 1 ? 'expired' : 'active', 'is_withdrawn' => false,
                'is_not_full' => $i > 1, 'created_at' => $now, 'updated_at' => $now];
            $pallets[] = ['id' => $i, 'pallet_number' => 'PAL-'.$code];
            $locations[] = ['pallet_id' => $i, 'warehouse_location' => 'A-'.$code, 'stored_at' => $now];
            $links[] = ['pallet_id' => $i, 'box_id' => $i];
        }
        DB::table('boxes')->insert($boxes);
        DB::table('pallets')->insert($pallets);
        DB::table('stock_locations')->insert($locations);
        DB::table('pallet_boxes')->insert($links);
    }

    public function test_pages_keep_global_totals_and_unique_rows_even_when_receipt_times_tie(): void
    {
        $this->stock(53);
        foreach (['part' => 'part_number', 'pallet' => 'pallet_id', 'box_id' => 'box_id', 'not_full' => 'box_id'] as $mode => $key) {
            $filters = ['search' => 'stock_', 'view_mode' => $mode, 'sort' => 'created_newest'];
            $count = $mode === 'not_full' ? 52 : 53;
            $first = $this->get(route('stock-view.index', $filters))->assertOk()->assertDontSee('allBoxNumbers')
                ->assertViewHas('summaryExpiredBox', $mode === 'not_full' ? 0 : 1)->viewData('pages');
            $this->assertCount(50, $first);
            $this->assertSame($count, $first->total());
            parse_str(parse_url($first->nextPageUrl(), PHP_URL_QUERY), $query);
            $this->assertEquals($filters + ['page' => '2'], $query);
            $last = $this->get(route('stock-view.index', $filters + ['page' => 999]))->assertOk()
                ->assertViewHas('summaryTotalBox', $count)->assertViewHas('summaryTotalPcs', $count * 10)
                ->viewData('pages');
            $this->assertSame(2, $last->currentPage());
            $this->assertCount($count - 50, $last);
            $this->assertCount($count, collect($first->items())->concat($last->items())->pluck($key)->unique());
        }
    }

    public function test_exports_include_the_entire_filter_in_order_even_from_the_last_page(): void
    {
        $this->stock(53);
        DB::table('boxes')->where('id', 53)->update(['part_number' => 'OUTSIDE']);
        foreach (['box-id' => ['box_number_desc', 'B', '000000'], 'part' => ['part_desc', 'A', 'STOCK_0'],
            'pallet' => ['pallet_desc', 'A', 'PAL-0']] as $mode => [$sort, $column, $prefix]) {
            $download = $this->get(route('stock-view.export-'.$mode, ['search' => 'stock_', 'page' => 2, 'sort' => $sort]))->assertOk();
            $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
            $sheet = $book->getActiveSheet();
            $this->assertSame(53, $sheet->getHighestDataRow(), $mode);
            $this->assertSame($prefix.'52', (string) $sheet->getCell($column.'2')->getValue(), $mode);
            $this->assertSame($prefix.'01', (string) $sheet->getCell($column.'53')->getValue(), $mode);
            $book->disconnectWorksheets();
        }
    }

    public function test_suggestions_are_scoped_bounded_and_use_literal_search(): void
    {
        $this->stock(12);
        $this->getJson(route('stock-view.suggestions', ['q' => 'stock_']))->assertOk()->assertJsonCount(8);
        $this->getJson(route('stock-view.suggestions', ['q' => 'a-012']))
            ->assertExactJson([['value' => 'A-012', 'types' => ['Lokasi']]]);
        $this->getJson(route('stock-view.suggestions', ['q' => 'PAL-001', 'not_full' => 1]))->assertExactJson([]);
        $this->get(route('stock-view.index', ['search' => '00000012']))->assertOk()
            ->assertViewHas('directBoxTarget', fn ($target) => $target['box_id'] === 12);
        $this->get(route('stock-view.index', ['search' => 'stock%']))->assertViewHas('summaryTotalBox', 0);
        $this->actingAs(User::factory()->create(['role' => 'sales']))
            ->getJson(route('stock-view.suggestions'))->assertForbidden();
    }

    public function test_shared_orphan_and_legacy_stock_do_not_duplicate_or_revive_history(): void
    {
        $this->stock(5);
        DB::table('stock_locations')->where('pallet_id', 1)->update(['warehouse_location' => 'Unknown']);
        DB::table('pallet_boxes')->insert(['pallet_id' => 2, 'box_id' => 1]);
        DB::table('pallets')->where('id', 3)->update(['deleted_at' => now()]);
        DB::table('boxes')->where('id', 4)->update(['is_withdrawn' => true]);
        DB::table('boxes')->where('id', 5)->update(['expired_status' => 'handled']);
        DB::table('pallets')->insert(['id' => 6, 'pallet_number' => 'PAL-006']);
        DB::table('stock_locations')->insert(['pallet_id' => 6, 'warehouse_location' => 'A-006', 'stored_at' => now()]);
        foreach ([4, 5, 6] as $id) {
            DB::table('pallet_items')->insert(['pallet_id' => $id, 'part_number' => 'LEGACY-'.$id,
                'box_quantity' => 2, 'pcs_quantity' => 40, 'created_at' => now()]);
        }

        $rows = $this->get(route('stock-view.index', ['view_mode' => 'box_id']))->assertOk()
            ->assertViewHas('summaryTotalBox', 5)->assertViewHas('summaryTotalPcs', 70)
            ->assertViewHas('summaryExpiredBox', 1)->viewData('groupedByBoxId');
        $this->assertSame([2, 2, null, 6], $rows->pluck('pallet_id')->all());
        $this->get(route('stock-view.index', ['search' => 'PAL-001']))->assertViewHas('summaryTotalBox', 0);
        $this->getJson(route('stock-view.suggestions', ['q' => 'PAL-']))->assertExactJson([
            ['value' => 'PAL-002', 'types' => ['Pallet']], ['value' => 'PAL-006', 'types' => ['Pallet']],
        ]);
        $this->getJson(route('stock-view.suggestions', ['q' => 'LEGACY']))
            ->assertExactJson([['value' => 'LEGACY-6', 'types' => ['No Part']]]);
    }
}
