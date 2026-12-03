<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_customers', fn (Blueprint $table) => $table->softDeletes());
    }

    public function down(): void
    {
        if (DB::table('export_customers')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Rollback ditolak karena status arsip Master Customer masih digunakan.');
        }

        Schema::table('export_customers', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
