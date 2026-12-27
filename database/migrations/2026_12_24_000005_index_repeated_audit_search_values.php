<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('audit_read_state', 'compact_search')) {
            return;
        }

        $connection = DB::connection();
        if ($connection instanceof MySqlConnection
            && ($connection->isMaria() || version_compare($connection->getServerVersion(), '8.0.21', '<'))) {
            return;
        }

        if (! Schema::hasTable('audit_read_search_atoms')) {
            $collation = $connection instanceof MySqlConnection
                ? DB::selectOne("SHOW FULL COLUMNS FROM audit_read_members WHERE Field = 'search_text'")->Collation
                : null;
            Schema::create('audit_read_search_atoms', function (Blueprint $table) use ($collation) {
                $table->increments('id');
                $value = $table->text('value');
                if ($collation !== null) {
                    $value->charset(explode('_', $collation, 2)[0])->collation($collation);
                }
                $table->unsignedBigInteger('activity_count')->default(0);
            });
        }
        if (! Schema::hasTable('audit_read_search_member_atoms')) {
            Schema::create('audit_read_search_member_atoms', function (Blueprint $table) {
                $table->unsignedBigInteger('audit_id')->primary();
                $table->json('atom_ids');
            });
        }
        if (! Schema::hasTable('audit_read_search_atom_activities')) {
            Schema::create('audit_read_search_atom_activities', function (Blueprint $table) {
                $table->unsignedInteger('atom_id');
                $table->unsignedBigInteger('representative_id')->index();
                $table->timestamp('activity_at')->nullable();
                $table->primary(['atom_id', 'representative_id']);
                $table->index(['atom_id', 'activity_at', 'representative_id'], 'audit_read_atom_page_order');
            });
        }
        if (! Schema::hasColumn('audit_read_state', 'search_atoms')) {
            Schema::table('audit_read_state', fn (Blueprint $table) => $table->boolean('search_atoms')->default(false));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_read_state')) {
            return;
        }
        if (Schema::hasColumn('audit_read_state', 'search_atoms')) {
            DB::table('audit_read_state')->where('search_atoms', true)->update(['phase' => 'empty']);
            Schema::table('audit_read_state', fn (Blueprint $table) => $table->dropColumn('search_atoms'));
        }
        foreach (['audit_read_search_atom_activities', 'audit_read_search_member_atoms', 'audit_read_search_atoms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
