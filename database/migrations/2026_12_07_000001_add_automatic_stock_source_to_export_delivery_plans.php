<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_delivery_plans', fn (Blueprint $table) => $table->string('automatic_stock_source', 24)->default('default'));
    }

    public function down(): void
    {
        if (DB::table('export_delivery_plans')->where('automatic_stock_source', '!=', 'default')->exists()) {
            throw new RuntimeException('Rollback ditolak karena pilihan sumber stok otomatis sudah digunakan.');
        }

        Schema::table('export_delivery_plans', fn (Blueprint $table) => $table->dropColumn('automatic_stock_source'));
    }
};
