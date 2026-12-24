<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_opname_sessions', function (Blueprint $table) {
            $table->unsignedInteger('scan_revision')->default(0);
        });
        Schema::table('stock_opname_announcements', function (Blueprint $table) {
            $table->foreignId('resume_session_id')->nullable()->constrained('stock_opname_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_opname_sessions')->where('status', 'paused')->exists()
            || DB::table('stock_opname_announcements')->whereNotNull('resume_session_id')->exists()) {
            throw new RuntimeException('Rollback ditolak karena sudah ada riwayat jeda Stock Opname.');
        }

        Schema::table('stock_opname_announcements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resume_session_id');
        });
        Schema::table('stock_opname_sessions', function (Blueprint $table) {
            $table->dropColumn('scan_revision');
        });
    }
};
