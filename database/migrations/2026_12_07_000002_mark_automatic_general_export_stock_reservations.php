<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_fulfillment_boxes', fn (Blueprint $table) => $table->boolean('automatic_general_stock')->default(false));
    }

    public function down(): void
    {
        if (DB::table('export_fulfillment_boxes')->where('automatic_general_stock', true)->exists()
            || DB::table('export_delivery_plans')->where('automatic_stock_source', '!=', 'default')->exists()) {
            throw new RuntimeException('Rollback ditolak karena sumber stok otomatis sudah digunakan.');
        }

        Schema::table('export_fulfillment_boxes', fn (Blueprint $table) => $table->dropColumn('automatic_general_stock'));
    }
};
