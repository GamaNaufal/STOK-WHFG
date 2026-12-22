<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_not_full_requests', function (Blueprint $table) {
            $table->index('export_delivery_plan_item_id', 'export_nf_delivery_item');
            $table->foreignId('export_planned_pallet_id')->nullable()
                ->constrained('export_planned_pallets', indexName: 'export_nf_pallet_fk')->nullOnDelete();
            $table->foreignId('export_planned_pallet_item_id')->nullable()
                ->constrained('export_planned_pallet_items', indexName: 'export_nf_pallet_item_fk')->nullOnDelete();
            $table->string('request_type', 16)->nullable();
            $table->string('box_number', 8)->nullable();
            $table->text('decision_notes')->nullable();
            $table->index(['status', 'box_number'], 'export_nf_status_box');
        });
        Schema::table('export_not_full_requests', fn (Blueprint $table) => $table->dropUnique('export_nf_capacity_unique'));

        // Old demand stays on the RD. Unfinished automatic records are retained for reference.
        DB::table('export_not_full_requests')->whereIn('status', ['waiting', 'prepared'])->update([
            'status' => 'cancelled',
            'decision_notes' => 'Alur beralih ke pengajuan manual Box Not Full Ekspor.',
            'revision' => DB::raw('revision + 1'),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback pengajuan manual memerlukan peninjauan jumlah RD dan riwayat Box Not Full.');
    }
};
