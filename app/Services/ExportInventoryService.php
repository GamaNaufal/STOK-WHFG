<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ExportInventoryService
{
    public function transaction(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            StockFreeze::assertWritable('export', exclusive: true);

            return $callback();
        }, 3);
    }

    /** Master customer edits and read-only previews still need a consistent view. */
    public function withoutStockChanges(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            StockFreeze::lockScope('export');

            return $callback();
        }, 3);
    }
}
