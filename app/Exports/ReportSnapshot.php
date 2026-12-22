<?php

namespace App\Exports;

use Closure;
use Illuminate\Support\Facades\DB;

final class ReportSnapshot
{
    public static function read(Closure $callback): mixed
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() === 0 && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        }

        return $connection->transaction($callback);
    }
}
