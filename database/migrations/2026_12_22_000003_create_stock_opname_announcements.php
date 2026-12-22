<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opname_announcements', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 16);
            $table->string('pending_scope', 16)->nullable()->unique();
            $table->uuid('request_token')->unique();
            $table->foreignId('announced_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('locks_at');
            $table->foreignId('stock_opname_session_id')->nullable()->unique('opname_announcement_session_unique')->constrained()->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_announcements');
    }
};
