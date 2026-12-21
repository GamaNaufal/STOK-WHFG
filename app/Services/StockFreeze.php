<?php

namespace App\Services;

use App\Models\StockOpnameSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StockFreeze
{
    public static function active(string $scope): ?StockOpnameSession
    {
        return StockOpnameSession::where('active_scope', $scope)->first();
    }

    public static function message(StockOpnameSession $session): string
    {
        return "Stok {$session->scope_label} terkunci selama Stock Opname {$session->code}. Coba lagi setelah sesi selesai.";
    }

    // Start takes the exclusive lock before reading stock. Writers hold at least
    // a shared lock until commit, including when no active session exists yet.
    public static function lockScope(string $scope, bool $exclusive = true): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Penguncian stok memerlukan transaksi database.');
        }

        $row = match ($scope) {
            'domestic' => DB::table('operation_locks')->where('name', 'global_delivery_pick'),
            'export' => DB::table('export_inventory_locks')->where('id', 1),
        };
        if (! $row->lock($exclusive)->first()) {
            throw new \RuntimeException('Pengunci stok belum tersedia. Periksa migrasi database.');
        }
    }

    public static function lockedSession(string $scope, bool $exclusive = false): ?StockOpnameSession
    {
        self::lockScope($scope, $exclusive);

        // This must be the first read after beginning a stock transaction.
        // The scope row already excludes starts. Locking a missing active_scope
        // would gap-lock the other scope's insert under InnoDB REPEATABLE READ.
        return self::active($scope);
    }

    public static function assertWritable(string $scope, bool $exclusive = false): void
    {
        if ($session = self::lockedSession($scope, $exclusive)) {
            throw ValidationException::withMessages(['stock_opname' => self::message($session)]);
        }
    }

    public static function localTransaction(callable $work, int $attempts = 1): mixed
    {
        return DB::transaction(function () use ($work) {
            self::assertWritable('domestic');

            return $work();
        }, $attempts);
    }
}
