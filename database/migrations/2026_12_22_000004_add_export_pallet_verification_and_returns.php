<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_fulfillment_boxes', function (Blueprint $table) {
            $table->uuid('verification_token')->nullable();
        });
        Schema::table('export_planned_pallets', function (Blueprint $table) {
            $table->boolean('revision_open')->default(false);
        });
        Schema::create('export_pallet_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('export_delivery_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('export_stock_box_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('original_pallet_id')->nullable()->constrained('export_stock_pallets')->nullOnDelete();
            $table->unsignedSmallInteger('pallet_position');
            $table->timestamps();
        });

        // Earlier versions allowed operators to take boxes as soon as picking started.
        DB::table('export_fulfillment_boxes as box')
            ->join('export_planned_pallet_items as item', 'item.id', '=', 'box.export_planned_pallet_item_id')
            ->whereNull('box.placed_at')->whereNotNull('box.picking_started_at')->whereNotNull('box.allocation_notice_id')
            ->select(['item.export_planned_pallet_id', 'box.allocation_notice_id'])->distinct()
            ->orderBy('item.export_planned_pallet_id')->orderBy('box.allocation_notice_id')->chunk(200, function ($groups) {
                foreach ($groups as $group) {
                    DB::table('export_fulfillment_boxes')->where('allocation_notice_id', $group->allocation_notice_id)
                        ->whereIn('export_planned_pallet_item_id', DB::table('export_planned_pallet_items')
                            ->where('export_planned_pallet_id', $group->export_planned_pallet_id)->select('id'))
                        ->whereNull('placed_at')->whereNotNull('picking_started_at')
                        ->update(['verification_token' => (string) Str::uuid()]);
                }
            });
    }

    public function down(): void
    {
        if (DB::table('export_pallet_returns')->exists()
            || DB::table('export_planned_pallets')->where('revision_open', true)->exists()
            || DB::table('export_fulfillment_boxes')->whereNull('placed_at')->whereNotNull('verification_token')->exists()) {
            throw new RuntimeException('Selesaikan pengembalian, revisi, dan verifikasi pallet sebelum rollback.');
        }
        Schema::dropIfExists('export_pallet_returns');
        Schema::table('export_planned_pallets', fn (Blueprint $table) => $table->dropColumn('revision_open'));
        Schema::table('export_fulfillment_boxes', fn (Blueprint $table) => $table->dropColumn('verification_token'));
    }
};
