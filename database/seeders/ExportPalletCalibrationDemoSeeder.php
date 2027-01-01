<?php

namespace Database\Seeders;

use App\Models\{ExportDeliveryPlan, ExportFulfillmentBox, ExportMasterLocation, ExportReceivingBatch, ExportReceivingBatchItem, PartSetting, User};
use App\Services\{ExportDeliveryPlanService, ExportInventoryService, ExportPalletPlanningService, ExportPickingService, ExportReceivingBatchService, ExportStockReceivingService};
use App\Support\BoxIdentity;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ExportPalletCalibrationDemoSeeder extends Seeder
{
    /** One local run. Keep any work an operator has already done on these RDs. */
    public function run(): void
    {
        $db = DB::connection();
        if (! app()->environment('local') || $db->getDriverName() !== 'mysql'
            || ! in_array($db->getConfig('host'), ['127.0.0.1', 'localhost'], true)
            || $db->getDatabaseName() !== 'stock') {
            throw new RuntimeException('Demo kalibrasi hanya untuk database stock di MySQL lokal.');
        }

        app(ExportInventoryService::class)->transaction(function () {
            $actor = User::where('role', 'admin')->where('is_active', true)->oldest('id')->firstOrFail();
            $cases = $this->cases();
            $codes = array_column($cases, 'code');
            $existing = ExportDeliveryPlan::withTrashed()->whereIn('plan_code', $codes)->get();
            if ($existing->count() === count($codes) && $existing->every(fn ($rd) => str_starts_with($rd->customer_name, 'Demo Kalibrasi '))) {
                $this->command?->info('Seluruh RD demo sudah ada. Progres sebelumnya dipertahankan.');
                return;
            }
            if ($existing->isNotEmpty() || PartSetting::withTrashed()->where('part_number', 'like', 'DKAL-%')->exists()
                || ExportMasterLocation::where('code', 'like', 'DKAL-%')->exists()
                || DB::table('export_delivery_plan_codes')->whereIn('code', $codes)->exists()
                || ExportReceivingBatchItem::whereBetween('box_number', ['00985001', '00985960'])->exists()) {
                throw new RuntimeException('Ada data dengan kode demo yang sama. Data lama tidak diubah.');
            }
            if (ExportReceivingBatch::where('created_by', $actor->id)->where('status', 'draft')->exists()) {
                throw new RuntimeException('Masih ada draft penerimaan milik admin. Tidak ada perubahan.');
            }

            // Planning normally runs the warehouse-wide allocator. Reject unrelated new commitments.
            $last = (int) ExportFulfillmentBox::max('id');
            $partIds = [];
            foreach ($cases as $index => $case) {
                $this->command?->info('Menyiapkan '.$case['code']);
                array_push($partIds, ...$this->scenario($actor, $index + 1, $case));
            }
            if (ExportFulfillmentBox::where('id', '>', $last)->whereNotIn('part_setting_id', $partIds)->exists()) {
                throw new RuntimeException('Alokasi menyentuh RD di luar demo. Seluruh transaksi dibatalkan.');
            }
        });
    }

    private function cases(): array
    {
        $three = array_fill(0, 3, ['A' => 36]);
        $xyz = ['X' => ['A' => 2], 'Y' => ['A' => 36], 'Z' => ['A' => 36]];
        $small = ['X' => ['A' => 1]];
        for ($n = 1; $n <= 14; $n++) $small['S'.$n] = ['A' => 4];
        $small['W'] = ['A' => 3];

        return [
            ['code' => 'DEMO-KAL-01-AUTO', 'offset' => 0, 'name' => '01 Coba Konfirmasi Semua',
                'stock' => $xyz + ['W' => ['A' => 34]], 'targets' => $three, 'actions' => ['draft'], 'reserved' => 0],
            ['code' => 'DEMO-KAL-02-PARSIAL', 'offset' => 200, 'name' => '02 Menunggu 34 box',
                'stock' => $xyz, 'targets' => $three, 'incoming' => ['A' => 34], 'reserved' => 74],
            ['code' => 'DEMO-KAL-03-SATUAN', 'offset' => 400, 'name' => '03 Konfirmasi satuan',
                'stock' => ['X' => ['A' => 20], 'Y' => ['B' => 36]], 'targets' => [['A' => 36], ['B' => 36]],
                'actions' => [1], 'incoming' => ['A' => 16], 'reserved' => 20],
            ['code' => 'DEMO-KAL-04-MANUAL', 'offset' => 500, 'name' => '04 Coba kalibrasi manual',
                'stock' => ['X' => ['A' => 36], 'Y' => ['B' => 36]], 'targets' => array_fill(0, 2, ['A' => 18, 'B' => 18]),
                'actions' => [1, 2, 'confirm_all'], 'reserved' => 72],
            ['code' => 'DEMO-KAL-05-CAMPUR', 'offset' => 600, 'name' => '05 Sumber campuran utuh',
                'stock' => ['X' => ['A' => 6, 'B' => 6], 'Y' => ['A' => 6, 'B' => 6]],
                'targets' => [['A' => 12], ['B' => 12]], 'reserved' => 24],
            ['code' => 'DEMO-KAL-06-KUNCI', 'offset' => 700, 'name' => '06 Pallet 1 dalam persiapan',
                'stock' => ['X' => ['A' => 6], 'Y' => ['A' => 6], 'Z' => ['A' => 6]],
                'targets' => array_fill(0, 3, ['A' => 6]), 'start' => true, 'reserved' => 18],
            ['code' => 'DEMO-KAL-07-FIFO', 'offset' => 800, 'name' => '07 Ambil sebagian dan scan',
                'stock' => ['X' => ['A' => 6], 'Y' => ['A' => 36], 'Z' => ['A' => 36]],
                'targets' => array_fill(0, 2, ['A' => 36]), 'reserved' => 72],
            ['code' => 'DEMO-KAL-08-20PLT', 'offset' => 900, 'name' => '08 Siap 15 dari 20 pallet',
                'stock' => $small, 'targets' => array_fill(0, 20, ['A' => 4]), 'reserved' => 60],
        ];
    }

    private function scenario(User $actor, int $index, array $case): array
    {
        $prefix = 'DKAL-'.$index.'-';
        $location = fn ($suffix) => ExportMasterLocation::create(['code' => $prefix.$suffix])->id;
        $parts = $totals = $rows = $items = [];
        foreach ($case['targets'] as $i => $target) {
            $entries = [];
            foreach ($target as $key => $count) {
                $parts[$key] ??= PartSetting::create(['part_number' => $prefix.$key, 'qty_box' => $key === 'A' ? 10 : 20]);
                $totals[$key] = ($totals[$key] ?? 0) + $count;
                $entries[] = ['part_setting_id' => $parts[$key]->id, 'box_quantity' => $count];
            }
            $rows[] = ['master_location_id' => $location('P'.($i + 1)), 'items' => $entries];
        }
        foreach ($parts as $key => $part) {
            $items[] = ['part_number' => $part->part_number, 'pcs_quantity' => $totals[$key] * $part->qty_box];
        }
        $sequence = 985000 + $case['offset'];
        $age = count($case['stock']) + 1;
        foreach ($case['stock'] as $suffix => $quantities) {
            $batch = $this->receive($actor, $parts, $quantities, $sequence, $age--);
            $locationId = $location($suffix);
            $placements = $batch->items()->with('stockBox')->get()->map(fn ($entry) => [
                'id' => $entry->stockBox->id, 'revision' => $entry->stockBox->revision, 'request_token' => (string) Str::uuid(),
                'location_id' => $locationId, 'box_limit' => array_sum($quantities),
            ])->all();
            app(ExportStockReceivingService::class)->placeMany($placements, $actor, receiptOnly: true);
        }
        $rd = app(ExportDeliveryPlanService::class)->save([
            'plan_code' => $case['code'], 'customer_name' => 'Demo Kalibrasi '.$case['name'],
            'delivery_deadline' => now()->addDays($index + 1)->toDateString(), 'source_type' => 'manual',
            'reserve_general_stock' => true, 'items' => $items,
        ], $actor);
        $service = app(ExportPalletPlanningService::class);
        $plan = null;
        foreach ($case['actions'] ?? ['confirm_all'] as $action) {
            $plan = $service->save($rd->id, [
                'action' => is_int($action) ? 'confirm' : $action, 'selected' => is_int($action) ? $action : null,
                'revision' => $plan?->revision ?? 0, 'delivery_revision' => $rd->revision,
                'pallets' => $plan ? $service->rows($plan->fresh()) : $rows,
            ], $actor);
        }
        if (isset($case['incoming'])) {
            $location('W');
            $batch = $this->receive($actor, $parts, $case['incoming'], $sequence, 0);
            $this->command?->info('Penerimaan susulan #'.$batch->id.' untuk '.$prefix.'W');
        }
        if ($index === 4) $location('EXTRA');
        if (! empty($case['start'])) {
            $pallet = $plan->pallets()->firstOrFail();
            $noticeId = $pallet->fulfillmentBoxes()->firstOrFail()->allocation_notice_id;
            $picking = app(ExportPickingService::class);
            $picking->start($pallet->id, $noticeId, $picking->startFingerprint($picking->rows($pallet->id, $noticeId)), $actor);
        }
        $ids = array_map(fn ($part) => $part->id, $parts);
        if (ExportFulfillmentBox::whereIn('part_setting_id', $ids)->count() !== $case['reserved']) {
            throw new RuntimeException('Jumlah reservasi tidak sesuai untuk '.$case['code']);
        }
        return array_values($ids);
    }

    private function receive(User $actor, array $parts, array $quantities, int &$sequence, int $age): ExportReceivingBatch
    {
        $service = app(ExportReceivingBatchService::class);
        $batch = $service->start($actor);
        foreach ($quantities as $key => $qty) {
            for ($i = 0; $i < $qty; $i++) {
                $number = sprintf('%08d', ++$sequence);
                if (BoxIdentity::lastCycle($number)) throw new RuntimeException('ID Box '.$number.' sudah pernah digunakan.');
                $batch = $service->scan($batch->id, [
                    'revision' => $batch->revision, 'scan_token' => (string) Str::uuid(),
                    'box_number' => $number, 'part_number' => $parts[$key]->part_number,
                ], $actor);
            }
        }
        return $service->process($batch->id, $batch->revision, $actor, now()->subDays($age));
    }
}
