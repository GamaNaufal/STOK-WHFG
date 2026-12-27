<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_read_state')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            if (! Schema::hasTable('audit_read_trigrams') || version_compare(DB::scalar('SELECT sqlite_version()'), '3.47.0', '<')) {
                return;
            }
            DB::statement("CREATE VIRTUAL TABLE IF NOT EXISTS audit_read_search_fts USING fts5(
                search_text, activity_key UNINDEXED, tokenize='trigram case_sensitive 1',
                content='', contentless_delete=1, contentless_unindexed=1)");
            DB::statement('CREATE INDEX IF NOT EXISTS audit_read_activity_search_order ON audit_read_activities (activity_key, activity_at, representative_id)');
        } elseif (Schema::hasTable('audit_read_mysql_grams')) {
            if (! Schema::hasColumn('audit_read_mysql_grams', 'activity_key')) {
                $columns = collect(DB::select('SHOW FULL COLUMNS FROM audit_read_members'))->pluck('Collation', 'Field');
                Schema::table('audit_read_mysql_grams', function (Blueprint $table) use ($columns) {
                    $table->string('activity_key', 191)->nullable();
                    $table->longText('search_text')->nullable();
                    $table->text('search_description')->nullable();
                    foreach ($table->getColumns() as $column) {
                        $collation = $columns[$column->name];
                        $column->charset(explode('_', $collation, 2)[0])->collation($collation);
                    }
                });
            }
        } else {
            return;
        }

        if (! Schema::hasColumn('audit_read_state', 'compact_search')) {
            Schema::table('audit_read_state', fn (Blueprint $table) => $table->boolean('compact_search')->default(false));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('audit_read_state', 'compact_search')) {
            return;
        }

        DB::table('audit_read_state')->where('compact_search', true)->update(['phase' => 'empty']);
        Schema::table('audit_read_state', fn (Blueprint $table) => $table->dropColumn('compact_search'));
        if (DB::getDriverName() === 'sqlite') {
            Schema::dropIfExists('audit_read_search_fts');
            // SQLite 3.53 can leave the persisted UNINDEXED column table after DROP.
            Schema::dropIfExists('audit_read_search_fts_content');
            DB::statement('DROP INDEX IF EXISTS audit_read_activity_search_order');
        } elseif (Schema::hasColumn('audit_read_mysql_grams', 'activity_key')) {
            Schema::table('audit_read_mysql_grams', fn (Blueprint $table) => $table->dropColumn(['activity_key', 'search_text', 'search_description']));
        }
    }
};
