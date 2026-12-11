<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_customers', function (Blueprint $table) {
            $table->json('warehouse_address')->nullable();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('export_customers')->whereNotNull('warehouse_address')->exists()) {
            throw new RuntimeException('Simpan data alamat gudang customer sebelum melakukan rollback.');
        }

        Schema::table('export_customers', fn (Blueprint $table) => $table->dropColumn('warehouse_address'));
    }
};
