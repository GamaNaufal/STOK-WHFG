<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_delivery_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained('export_delivery_plans')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_token')->nullable()->unique();
            $table->string('request_hash', 64)->nullable();
            $table->string('status', 20)->default('pending');
            $table->json('payload');
            $table->json('proposal');
            $table->timestamps();
            $table->index(['delivery_id', 'status']);
        });
        Schema::create('export_delivery_revision_pallets', function (Blueprint $table) {
            $table->foreignId('revision_id')->constrained('export_delivery_revisions')->cascadeOnDelete();
            $table->foreignId('pallet_id')->constrained('export_planned_pallets')->cascadeOnDelete();
            $table->primary(['revision_id', 'pallet_id'], 'export_delivery_revision_pallet_pk');
        });
    }

    public function down(): void
    {
        if (DB::table('export_delivery_revisions')->exists()) {
            throw new RuntimeException('Rekonsiliasi riwayat revisi delivery sebelum melakukan rollback.');
        }

        Schema::dropIfExists('export_delivery_revision_pallets');
        Schema::dropIfExists('export_delivery_revisions');
    }
};
