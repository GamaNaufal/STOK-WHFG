<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            return;
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $keyCollation = $descriptionCollation = $referenceCollation = null;
        if (! $sqlite) {
            // Match the legacy CASE expression and raw description rather than server defaults.
            $entries = app(\App\Services\AuditTrailActivities::class)->indexEntries();
            $key = DB::query()->fromSub($entries, 'audit_entries')->select('activity_key')->whereRaw('1 = 0');
            $keyCollation = $this->collationOf($key);
            $descriptionCollation = $this->collationOf(DB::table('audit_logs')->select('description')->whereRaw('1 = 0'));
            $referenceCollation = $this->collationOf(DB::table('audit_logs')
                ->selectRaw(app(\App\Services\AuditTrailSearch::class)->deliveryValue('new_values', false))->whereRaw('1 = 0'));
        }
        if (Schema::hasTable('audit_read_state')) {
            // MySQL DDL commits each step. An interrupted migration can be retried from the source.
            $this->down();
        }

        Schema::create('audit_read_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('phase', 12);
            $table->unsignedBigInteger('processed_id')->default(0);
            $table->unsignedBigInteger('build_end')->default(0);
            $table->boolean('trigram')->default(false);
            $table->boolean('references_index')->default(true);
            $table->boolean('fts_keys')->default(false);
        });
        Schema::create('audit_read_dirty', function (Blueprint $table) {
            $table->char('kind', 1);
            $table->unsignedBigInteger('source_id');
            $table->primary(['kind', 'source_id']);
        });
        Schema::create('audit_read_members', function (Blueprint $table) use ($keyCollation, $descriptionCollation) {
            $table->unsignedBigInteger('audit_id')->primary();
            $key = $table->string('activity_key', 191)->index();
            $table->timestamp('activity_at')->nullable();
            $table->boolean('preferred');
            $table->text('box_count');
            $table->string('expiry_header_type', 50)->nullable();
            $table->longText('search_text')->nullable();
            $description = $table->text('search_description')->nullable();
            if ($keyCollation !== null) {
                $key->charset($keyCollation->Charset)->collation($keyCollation->Collation);
                $description->charset($descriptionCollation->Charset)->collation($descriptionCollation->Collation);
                $table->boolean('search_legacy')->index();
            }
        });
        Schema::create('audit_read_references', function (Blueprint $table) use ($referenceCollation) {
            $table->unsignedBigInteger('audit_id');
            $table->unsignedTinyInteger('slot');
            $reference = $table->longText('reference');
            if ($referenceCollation !== null) {
                $reference->charset($referenceCollation->Charset)->collation($referenceCollation->Collation);
            }
            $table->primary(['audit_id', 'slot']);
        });
        $referenceColumn = DB::getDriverName() === 'sqlite' ? 'reference' : 'reference(32)';
        DB::statement('CREATE INDEX audit_read_order_reference ON audit_read_references ('.$referenceColumn.')');
        Schema::create('audit_read_activities', function (Blueprint $table) use ($keyCollation) {
            $key = $table->string('activity_key', 191)->primary();
            if ($keyCollation !== null) {
                $key->charset($keyCollation->Charset)->collation($keyCollation->Collation);
            }
            $table->unsignedBigInteger('representative_id')->unique();
            $table->timestamp('activity_at')->nullable();
            $table->string('day', 10);
            $table->unsignedBigInteger('member_count');
            $table->decimal('box_count', 30, 8);
            $table->index(['day', 'activity_at', 'representative_id'], 'audit_read_day_order');
        });
        Schema::create('audit_read_days', function (Blueprint $table) {
            $table->string('day', 10)->primary();
            $table->unsignedBigInteger('activity_count');
        });
        Schema::table('audit_logs', fn (Blueprint $table) => $table->index(['type', 'model_id'], 'audit_read_model_lookup'));

        $trigram = false;
        if ($sqlite && (int) DB::scalar("SELECT sqlite_compileoption_used('ENABLE_FTS5')") === 1
            && version_compare(DB::scalar('SELECT sqlite_version()'), '3.34.0', '>=')) {
            DB::statement("CREATE VIRTUAL TABLE audit_read_trigrams USING fts5(search_text, activity_key UNINDEXED, tokenize='trigram', detail=full)");
            $trigram = true;
        } elseif (! $sqlite && \App\Services\AuditTrailSearch::mysqlTrigramSupported()) {
            Schema::create('audit_read_mysql_grams', function (Blueprint $table) {
                $table->engine('InnoDB');
                $table->unsignedBigInteger('audit_id')->primary();
                $table->boolean('indexed')->index();
                $table->longText('terms')->charset('ascii')->nullable();
                $table->fullText('terms', 'audit_read_terms_fulltext');
            });
            $trigram = true;
        }
        DB::table('audit_read_state')->insert(['id' => 1, 'phase' => 'empty', 'trigram' => $trigram, 'fts_keys' => $sqlite && $trigram]);

        // Capture writes made by all application versions and by SQL imports in the same transaction.
        foreach (['audit_logs' => ['l', 'id'], 'export_receiving_batch_items' => ['r', 'export_stock_box_id']] as $table => [$kind, $column]) {
            foreach (['insert' => ['NEW'], 'update' => ['OLD', 'NEW'], 'delete' => ['OLD']] as $event => $rows) {
                $statements = [];
                foreach ($rows as $row) {
                    $statements[] = $sqlite
                        ? "INSERT INTO audit_read_dirty (kind, source_id) SELECT '{$kind}', {$row}.{$column} WHERE {$row}.{$column} IS NOT NULL ON CONFLICT DO NOTHING"
                        : "INSERT INTO audit_read_dirty (kind, source_id) SELECT '{$kind}', {$row}.{$column} FROM DUAL WHERE {$row}.{$column} IS NOT NULL ON DUPLICATE KEY UPDATE source_id = {$row}.{$column}";
                }
                $name = "audit_read_{$kind}_{$event}";
                $body = implode('; ', $statements).';';
                $forEach = $sqlite ? '' : ' FOR EACH ROW';
                DB::unprepared("CREATE TRIGGER {$name} AFTER {$event} ON {$table}{$forEach} BEGIN {$body} END");
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_read_state')) {
            return;
        }
        DB::table('audit_read_state')->where('id', 1)->update(['phase' => 'empty']);

        foreach (['l', 'r'] as $kind) {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS audit_read_{$kind}_{$event}");
            }
        }
        if (Schema::hasIndex('audit_logs', 'audit_read_model_lookup')) {
            Schema::table('audit_logs', fn (Blueprint $table) => $table->dropIndex('audit_read_model_lookup'));
        }
        foreach (['audit_read_trigrams', 'audit_read_mysql_grams', 'audit_read_days', 'audit_read_activities', 'audit_read_references', 'audit_read_members', 'audit_read_dirty', 'audit_read_state'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function collationOf(\Illuminate\Database\Query\Builder $query): object
    {
        $name = DB::scalar('SELECT COLLATION(('.$query->toSql().'))', $query->getBindings());
        $collation = DB::selectOne('SHOW COLLATION WHERE Collation = ?', [$name]);

        return $collation ?? throw new RuntimeException('Cannot determine the original audit collation.');
    }
};
