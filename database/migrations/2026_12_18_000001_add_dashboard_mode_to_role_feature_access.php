<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('role_feature_access', function (Blueprint $table) {
            $table->string('dashboard_mode', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('role_feature_access', function (Blueprint $table) {
            $table->dropColumn('dashboard_mode');
        });
    }
};
