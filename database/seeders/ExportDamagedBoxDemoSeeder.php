<?php

namespace Database\Seeders;

use App\Models\ExportCustomer;
use App\Models\ExportDeliveryPlan;
use App\Models\ExportMasterLocation;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use App\Models\PartSetting;
use App\Models\User;
use App\Services\ExportCustomerService;
use App\Services\ExportDeliveryPlanService;
use App\Services\ExportFulfillmentCompletionService;
use App\Services\ExportInventoryService;
use App\Services\ExportPalletPlanningService;
use App\Services\ExportStockAllocationNoticeService;
use App\Services\ExportStockReceivingService;
use App\Support\BoxIdentity;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

class ExportDamagedBoxDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('Seeder demo box rusak hanya tersedia pada APP_ENV=local.');
        }

        $actor = User::where('role', 'admin')->where('is_active', true)->oldest('id')->first();
        if (! $actor) {
            throw new RuntimeException('Seeder demo memerlukan akun Admin Utama lokal yang aktif untuk mencatat transaksi.');
        }

        foreach (['FIFO' => '009841', 'MANUAL' => '009842'] as $mode => $prefix) {
            $code = 'DEMO-RUSAK-'.$mode;
            $this->createScenario($code, $prefix, $actor);
            $this->command?->info($code.' · Box rusak '.$prefix.'02 pada Pallet 2. Kandidat '.$prefix.'03 (customer lain), '.$prefix.'04 (Umum), '.$prefix.'05 (customer tujuan).');
        }
    }

    private function createScenario(string $code, string $prefix, User $actor): void
    {
        app(ExportInventoryService::class)->transaction(function () use ($code, $prefix, $actor) {
            $partNumber = $code.'-P10';
            $existing = ExportDeliveryPlan::withTrashed()->where('plan_code', $code)->first();
            if ($existing) {
                if (! $existing->items()->where('part_number', $partNumber)->exists()
                    || ! ExportStockBox::withTrashed()->where('box_number', $prefix.'02')->where('part_number', $partNumber)->exists()) {
                    throw new RuntimeException('Kode '.$code.' sudah dipakai oleh data lain.');
                }
                $this->command?->info($code.' sudah tersedia, hasil percobaan sebelumnya dipertahankan.');

                return;
            }

            foreach (['01', '02', '03', '04', '05'] as $suffix) {
                if (BoxIdentity::lastCycle($prefix.$suffix) || BoxIdentity::unavailable($prefix.$suffix)) {
                    throw new RuntimeException('ID demo '.$prefix.$suffix.' sudah dipakai. Data asli dipertahankan.');
                }
            }
            if (PartSetting::withTrashed()->where('part_number', $partNumber)->exists()) {
                throw new RuntimeException('Nomor part '.$partNumber.' sudah dipakai oleh data lain.');
            }

            $alpha = $this->customer('DEMO-RUSAK-A', 'PT Demo Rusak Alpha', $actor);
            $beta = $this->customer('DEMO-RUSAK-B', 'PT Demo Rusak Beta', $actor);
            $part = PartSetting::create(['part_number' => $partNumber, 'qty_box' => 10]);
            $delivery = app(ExportDeliveryPlanService::class)->save([
                'plan_code' => $code, 'customer_id' => $alpha->id, 'customer_name' => $alpha->name,
                'delivery_deadline' => now()->addWeek()->toDateString(), 'source_type' => 'manual',
                'reserve_customer_stock' => true, 'reserve_general_stock' => true,
                'items' => [['part_number' => $part->part_number, 'pcs_quantity' => 20]],
            ], $actor);
            $plan = app(ExportPalletPlanningService::class)->save($delivery->id, [
                'revision' => 0, 'delivery_revision' => $delivery->revision, 'action' => 'finalize',
                'pallets' => array_map(fn ($position) => [
                    'master_location_id' => ExportMasterLocation::create(['code' => $code.'-P'.$position])->id,
                    'items' => [['part_setting_id' => $part->id, 'box_quantity' => 1]],
                ], [1, 2]),
            ], $actor);
            $notice = ExportStockAllocationNotice::where('export_pallet_plan_id', $plan->id)->sole();
            app(ExportStockAllocationNoticeService::class)->acknowledge($delivery->id, $notice->id, $plan->revision, $actor);

            $receiving = app(ExportStockReceivingService::class);
            foreach ($plan->pallets()->get() as $pallet) {
                $box = $this->receive($prefix.'0'.$pallet->position, $partNumber, $alpha, 8 - $pallet->position, $actor);
                $receiving->place($box->id, ['revision' => $box->revision, 'request_token' => Str::uuid()->toString()], $actor);
                $pallet->refresh();
                app(ExportFulfillmentCompletionService::class)->ready($delivery->id, $pallet->id, [
                    'revision' => $plan->revision, 'fulfillment_revision' => $pallet->fulfillment_revision,
                    'location_id' => $pallet->master_location_id, 'placement_confirmed' => true, 'request_token' => Str::uuid()->toString(),
                ], $actor);
            }

            $destination = ['location_id' => ExportMasterLocation::create(['code' => $code.'-CAD'])->id];
            foreach ([['03', $beta, 35], ['04', null, 25], ['05', $alpha, 15]] as [$suffix, $owner, $days]) {
                $candidate = $this->receive($prefix.$suffix, $partNumber, $owner, $days, $actor);
                $stored = $receiving->place($candidate->id, $destination + [
                    'revision' => $candidate->revision, 'request_token' => Str::uuid()->toString(),
                ], $actor);
                $destination = ['pallet_id' => $stored->current_pallet_id];
            }
        });
    }

    private function customer(string $code, string $name, User $actor): ExportCustomer
    {
        $customer = ExportCustomer::withTrashed()->where('code', $code)->first();
        if ($customer && ($customer->trashed() || ! $customer->is_active || $customer->name !== $name)) {
            throw new RuntimeException('Kode customer demo '.$code.' tidak tersedia.');
        }

        return $customer ?? app(ExportCustomerService::class)->save(['code' => $code, 'name' => $name, 'is_active' => true], $actor);
    }

    private function receive(string $number, string $part, ?ExportCustomer $owner, int $age, User $actor): ExportStockBox
    {
        return app(ExportStockReceivingService::class)->receive([
            'box_number' => $number, 'part_number' => $part, 'customer_id' => $owner?->id,
            'receive_token' => Str::uuid()->toString(),
        ], $actor, receivedAt: now()->subDays($age));
    }
}
