<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'pallet_boxes_box_pallet_lookup';

    public function up(): void
    {
        foreach (Schema::getIndexes('pallet_boxes') as $index) {
            if (array_slice($index['columns'], 0, 2) === ['box_id', 'pallet_id']) return;
        }

        Schema::table('pallet_boxes', fn (Blueprint $table) =>
            $table->index(['box_id', 'pallet_id'], self::INDEX));
    }

    public function down(): void
    {
        if (Schema::hasIndex('pallet_boxes', self::INDEX)) {
            // InnoDB can silently drop the original FK index once the composite covers it.
            if (Schema::getConnection()->getDriverName() === 'mysql'
                && ! collect(Schema::getIndexes('pallet_boxes'))->contains(fn ($index) =>
                    $index['name'] !== self::INDEX && $index['columns'][0] === 'box_id')) {
                Schema::table('pallet_boxes', fn (Blueprint $table) => $table->index('box_id'));
            }
            Schema::table('pallet_boxes', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
