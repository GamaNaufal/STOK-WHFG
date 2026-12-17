<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_stock_allocation_notices', function (Blueprint $table) {
            $table->boolean('automatic_preparation')->default(false);
        });
        Schema::table('export_stock_allocation_notices', function (Blueprint $table) {
            $table->unique(['export_pallet_plan_id', 'plan_revision', 'automatic_preparation'], 'export_allocation_notice_workflow_unique');
            $table->dropUnique('export_allocation_notice_revision_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback persiapan otomatis memerlukan rekonsiliasi antrean penempatan ekspor.');
    }
};
