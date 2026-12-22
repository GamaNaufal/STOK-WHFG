<?php

namespace App\Exports;

use Generator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use PDO;

final class ReportCursor
{
    public static function newestBatches(EloquentBuilder $query, string $timestamp, int $size = 500): Generator
    {
        $query = (clone $query)->reorder($timestamp, 'desc')->orderByDesc('id');
        $last = null;
        do {
            $batch = clone $query;
            if ($last !== null) {
                $date = $last->getRawOriginal($timestamp);
                $batch->where(function ($boundary) use ($last, $date, $timestamp) {
                    if ($date === null) {
                        $boundary->whereNull($timestamp)->where('id', '<', $last->id);

                        return;
                    }

                    $boundary->where($timestamp, '<', $date)->orWhereNull($timestamp)
                        ->orWhere(fn ($sameDate) => $sameDate->where($timestamp, $date)->where('id', '<', $last->id));
                });
            }
            $models = $batch->limit($size)->get();
            if ($models->isNotEmpty()) {
                yield $models;
            }
            $last = $models->last();
        } while ($models->count() === $size);
    }

    public static function rows(Builder $query): Generator
    {
        $connection = $query->getConnection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            yield from $query->cursor();

            return;
        }

        // PDO MySQL normally buffers the entire result even when Laravel uses cursor().
        // Use the same connection as the report's transaction and finish this result before
        // starting another query on it.
        $pdo = $connection->getPdo();
        $attribute = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        $previous = $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, false);
        try {
            yield from $query->useWritePdo()->cursor();
        } finally {
            $pdo->setAttribute($attribute, $previous);
        }
    }
}
