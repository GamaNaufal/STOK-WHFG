<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_customer_stock_exceptions', function (Blueprint $table) {
            $table->unsignedBigInteger('export_customer_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('export_customer_stock_exceptions')->whereNull('export_customer_id')->exists()) {
            throw new RuntimeException('Rollback ditolak karena riwayat pengecualian Stok Umum sudah tercatat.');
        }

        Schema::table('export_customer_stock_exceptions', function (Blueprint $table) {
            $table->unsignedBigInteger('export_customer_id')->nullable(false)->change();
        });
    }
};
