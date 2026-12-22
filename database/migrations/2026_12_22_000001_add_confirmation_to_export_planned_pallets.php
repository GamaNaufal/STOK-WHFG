<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_planned_pallets', function (Blueprint $table) {
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('export_planned_pallets')->whereNotNull('confirmed_at')->exists()) {
            throw new RuntimeException('Rollback memerlukan rekonsiliasi konfirmasi pallet ekspor.');
        }

        Schema::table('export_planned_pallets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn('confirmed_at');
        });
    }
};
