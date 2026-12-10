<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_damaged_box_replacements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('damaged_box_id')->unique()->constrained('export_stock_boxes')->restrictOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('export_planned_pallet_items')->nullOnDelete();
            $table->foreignId('replacement_box_id')->nullable()->constrained('export_stock_boxes')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['item_id', 'replacement_box_id', 'cancelled_at'], 'export_damaged_pending_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('export_damaged_box_replacements')->exists()) {
            throw new RuntimeException('Rollback memerlukan rekonsiliasi riwayat penggantian box rusak.');
        }

        Schema::dropIfExists('export_damaged_box_replacements');
    }
};
